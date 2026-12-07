use std::collections::HashSet;
use std::convert::Infallible;
use std::net::{Ipv4Addr, SocketAddr};
use std::sync::Arc;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use http_body_util::{BodyExt, Full, Limited};
use hyper::body::{Bytes, Incoming};
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper::{Method, Request, Response, StatusCode};
use hyper_util::rt::TokioIo;
use serde::Deserialize;
use serde_json::{Value, json};
use subtle::ConstantTimeEq;
use tokio::net::TcpListener;
use tokio::sync::Semaphore;
use tokio::time::timeout;

use crate::admission::MAX_DISCOVERY_ADDRESSES;
use crate::config::AgentConfig;
use crate::miner::{
    AgentError, ExpectedIdentity, PoolWriteItem, clamp_timeout, discover_targets, identify_miner,
    read_pools, telemetry_miner, write_pools,
};

const MAX_BODY_BYTES: usize = 64 * 1024;

#[derive(Clone)]
pub struct ServerState {
    pub internal_token: String,
    pub reload_from_env: bool,
    pub fixed_config: Option<AgentConfig>,
    pub discover_permits: Arc<Semaphore>,
}

impl ServerState {
    pub fn new(
        internal_token: String,
        reload_from_env: bool,
        fixed_config: Option<AgentConfig>,
    ) -> Self {
        Self {
            internal_token,
            reload_from_env,
            fixed_config,
            discover_permits: Arc::new(Semaphore::new(2)),
        }
    }

    fn load_config(&self) -> Result<AgentConfig, AgentError> {
        if self.reload_from_env {
            AgentConfig::load_from_env()
        } else if let Some(cfg) = &self.fixed_config {
            Ok(cfg.clone())
        } else {
            Err(AgentError::DestinationDenied)
        }
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct DiscoverRequest {
    scope: String,
    timeout_ms: Option<u64>,
    #[serde(default)]
    excluded: HashSet<Ipv4Addr>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct AddressRequest {
    address: String,
    timeout_ms: Option<u64>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct PoolWriteRequest {
    address: String,
    expected_identity: ExpectedIdentity,
    pools: Vec<PoolWriteItem>,
    timeout_ms: Option<u64>,
}

pub async fn serve(listener: TcpListener, state: ServerState) -> anyhow::Result<()> {
    loop {
        let stream = match listener.accept().await {
            Ok((stream, _)) => stream,
            Err(err) => {
                eprintln!(
                    "{}",
                    json!({
                        "at": utc_now(),
                        "asic_rs_action": "accept_error",
                        "error": err.to_string(),
                    })
                );
                tokio::time::sleep(Duration::from_millis(50)).await;
                continue;
            }
        };
        let io = TokioIo::new(stream);
        let state = state.clone();
        tokio::spawn(async move {
            let service = service_fn(move |req| handle_request(req, state.clone()));
            if let Err(err) = http1::Builder::new().serve_connection(io, service).await {
                eprintln!(
                    "{}",
                    json!({
                        "at": utc_now(),
                        "asic_rs_action": "connection_error",
                        "error": err.to_string(),
                    })
                );
            }
        });
    }
}

pub async fn bind_loopback(addr: SocketAddr) -> anyhow::Result<TcpListener> {
    if !addr.ip().is_loopback() {
        anyhow::bail!("asic-rs-agent refuses to bind non-loopback address {addr}");
    }
    Ok(TcpListener::bind(addr).await?)
}

pub async fn handle_request(
    req: Request<Incoming>,
    state: ServerState,
) -> Result<Response<Full<Bytes>>, Infallible> {
    let started = Instant::now();
    let method = req.method().clone();
    let path = req.uri().path().to_string();
    let run_id = req
        .headers()
        .get("x-testbench-run")
        .and_then(|v| v.to_str().ok())
        .filter(|s| is_valid_ulid(s))
        .map(ToString::to_string);

    if !authorized(&req, &state.internal_token) {
        log_event("auth_rejected", &path, run_id.as_deref(), started, Some("unauthenticated"));
        return Ok(error_response(&AgentError::Unauthenticated));
    }

    if method == Method::GET && path == "/health" {
        return Ok(json_response(
            StatusCode::OK,
            json!({
                "status": "ok",
                "service": "asic-rs-agent",
                "asic_rs_version": "0.8.11",
            }),
        ));
    }

    if method != Method::POST {
        return Ok(error_response(&AgentError::InvalidRequest));
    }

    let is_json = req
        .headers()
        .get(hyper::header::CONTENT_TYPE)
        .and_then(|v| v.to_str().ok())
        .is_some_and(|ct| ct.split(';').next().is_some_and(|m| m.trim() == "application/json"));
    if !is_json {
        return Ok(error_response(&AgentError::InvalidRequest));
    }

    let limited = Limited::new(req.into_body(), MAX_BODY_BYTES);
    let body = match limited.collect().await {
        Ok(collected) => collected.to_bytes(),
        Err(_) => return Ok(error_response(&AgentError::InvalidRequest)),
    };

    let outcome: Result<Value, AgentError> = async {
        let config = state.load_config()?;
        match path.as_str() {
            "/discover" => {
                let payload: DiscoverRequest =
                    serde_json::from_slice(&body).map_err(|_| AgentError::InvalidRequest)?;
                let deadline = Instant::now() + clamp_timeout(payload.timeout_ms);
                let mut targets = config
                    .admission
                    .admit_scope(&payload.scope, MAX_DISCOVERY_ADDRESSES)?;
                targets.retain(|address| !payload.excluded.contains(address));
                if targets.is_empty() {
                    return Err(AgentError::DestinationDenied);
                }
                let remaining = deadline
                    .checked_duration_since(Instant::now())
                    .filter(|d| !d.is_zero())
                    .ok_or(AgentError::Timeout)?;
                let _permit = timeout(
                    remaining.min(Duration::from_millis(2000)),
                    state.discover_permits.clone().acquire_owned(),
                )
                .await
                .map_err(|_| AgentError::Timeout)?
                .map_err(|_| AgentError::InternalError)?;
                let result = discover_targets(targets, deadline, run_id.as_deref()).await?;
                Ok(json!({
                    "miners": result.miners,
                    "truncated": result.truncated,
                    "error": null,
                }))
            }
            "/identify" => {
                let payload: AddressRequest =
                    serde_json::from_slice(&body).map_err(|_| AgentError::InvalidRequest)?;
                let identity =
                    identify_miner(&config, &payload.address, payload.timeout_ms).await?;
                Ok(json!({ "identity": identity, "error": null }))
            }
            "/telemetry" => {
                let payload: AddressRequest =
                    serde_json::from_slice(&body).map_err(|_| AgentError::InvalidRequest)?;
                let telemetry =
                    telemetry_miner(&config, &payload.address, payload.timeout_ms).await?;
                Ok(json!({ "telemetry": telemetry, "error": null }))
            }
            "/pools/read" => {
                let payload: AddressRequest =
                    serde_json::from_slice(&body).map_err(|_| AgentError::InvalidRequest)?;
                let pools = read_pools(&config, &payload.address, payload.timeout_ms).await?;
                Ok(json!({ "pools": pools, "error": null }))
            }
            "/pools/write" => {
                let payload: PoolWriteRequest =
                    serde_json::from_slice(&body).map_err(|_| AgentError::InvalidRequest)?;
                let pools = write_pools(
                    &config,
                    &payload.address,
                    &payload.expected_identity,
                    &payload.pools,
                    payload.timeout_ms,
                )
                .await?;
                Ok(json!({ "applied": true, "pools": pools, "error": null }))
            }
            _ => Err(AgentError::InvalidRequest),
        }
    }
    .await;

    match outcome {
        Ok(value) => {
            log_event("request_ok", &path, run_id.as_deref(), started, None);
            Ok(json_response(StatusCode::OK, value))
        }
        Err(err) => {
            log_event("request_error", &path, run_id.as_deref(), started, Some(err.code()));
            Ok(error_response(&err))
        }
    }
}

fn authorized<B>(req: &Request<B>, expected_token: &str) -> bool {
    if expected_token.len() < 32 {
        return false;
    }
    let Some(header) = req
        .headers()
        .get(hyper::header::AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
    else {
        return false;
    };
    let expected = format!("Bearer {expected_token}");
    if header.len() != expected.len() {
        return false;
    }
    bool::from(header.as_bytes().ct_eq(expected.as_bytes()))
}

fn error_response(err: &AgentError) -> Response<Full<Bytes>> {
    let status = StatusCode::from_u16(err.http_status()).unwrap_or(StatusCode::UNPROCESSABLE_ENTITY);
    json_response(status, json!({ "data": null, "error": err.code() }))
}

fn json_response(status: StatusCode, payload: Value) -> Response<Full<Bytes>> {
    let body = serde_json::to_vec(&payload).unwrap_or_else(|_| b"{}".to_vec());
    Response::builder()
        .status(status)
        .header(hyper::header::CONTENT_TYPE, "application/json")
        .header(hyper::header::CACHE_CONTROL, "no-store")
        .body(Full::new(Bytes::from(body)))
        .unwrap_or_else(|_| Response::new(Full::new(Bytes::from_static(b"{}"))))
}

fn log_event(
    action: &str,
    path: &str,
    run_id: Option<&str>,
    started: Instant,
    error_code: Option<&str>,
) {
    eprintln!(
        "{}",
        json!({
            "at": utc_now(),
            "run_id": run_id,
            "asic_rs_action": action,
            "path": path,
            "elapsed_ms": started.elapsed().as_millis() as u64,
            "error_code": error_code,
        })
    );
}

pub(crate) fn utc_now() -> String {
    let secs = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0);
    let days = (secs / 86_400) as i64;
    let rem = secs % 86_400;
    let hour = rem / 3600;
    let min = (rem % 3600) / 60;
    let sec = rem % 60;
    let (year, month, day) = civil_from_days(days);
    format!("{year:04}-{month:02}-{day:02}T{hour:02}:{min:02}:{sec:02}Z")
}

// Howard Hinnant's civil-from-days algorithm for UTC timestamps without extra crates.
fn civil_from_days(z: i64) -> (i64, u32, u32) {
    let z = z + 719_468;
    let era = if z >= 0 { z } else { z - 146_096 } / 146_097;
    let doe = (z - era * 146_097) as u64;
    let yoe = (doe - doe / 1460 + doe / 36524 - doe / 146_096) / 365;
    let y = (yoe as i64) + era * 400;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = doy - (153 * mp + 2) / 5 + 1;
    let m = if mp < 10 { mp + 3 } else { mp - 9 };
    let year = y + i64::from(m <= 2);
    (year, m as u32, d as u32)
}

fn is_valid_ulid(value: &str) -> bool {
    let bytes = value.as_bytes();
    bytes.len() == 26
        && (b'0'..=b'7').contains(&bytes[0])
        && bytes[1..].iter().all(|b| {
            matches!(
                b,
                b'0'..=b'9' | b'A'..=b'H' | b'J'..=b'K' | b'M'..=b'N' | b'P'..=b'T' | b'V'..=b'Z'
            )
        })
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::io::ErrorKind;
    use std::net::{IpAddr, Ipv4Addr};
    use std::sync::atomic::{AtomicUsize, Ordering};
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    use tokio::net::TcpStream;

    fn test_server_url(port: u16) -> String {
        format!("http://127.0.0.1:{port}")
    }

    async fn send_http(
        port: u16,
        method: &str,
        path: &str,
        token: Option<&str>,
        body: &str,
    ) -> (u16, Value) {
        let mut stream = TcpStream::connect(("127.0.0.1", port)).await.unwrap();
        let auth_header = token
            .map(|t| format!("Authorization: Bearer {t}\r\n"))
            .unwrap_or_default();
        let req = format!(
            "{method} {path} HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/json\r\n{auth_header}Content-Length: {}\r\nConnection: close\r\n\r\n{body}",
            body.len()
        );
        stream.write_all(req.as_bytes()).await.unwrap();
        let mut buf = Vec::new();
        stream.read_to_end(&mut buf).await.unwrap();
        let raw = String::from_utf8_lossy(&buf);
        let (head, resp_body) = raw.split_once("\r\n\r\n").unwrap();
        let status: u16 = head
            .lines()
            .next()
            .unwrap()
            .split_whitespace()
            .nth(1)
            .unwrap()
            .parse()
            .unwrap();
        let json: Value = serde_json::from_str(resp_body).unwrap();
        (status, json)
    }

    const STOCK_DIGEST_CHALLENGE: &str =
        "WWW-Authenticate: Digest realm=\"antMiner Configuration\", nonce=\"stock-test-nonce\"\r\n";

    // RFC 2069 MD5 responses for the test username, password, nonce and request path.
    fn authenticated_stock_body(path: &str, request: &str) -> Option<&'static str> {
        let (digest, body) = match path {
            "/cgi-bin/miner_type.cgi" => (
                "7c2ec5da152b2dd6cfe912b9ca0b69ec",
                r#"{"miner_type":"Antminer S21"}"#,
            ),
            "/cgi-bin/get_system_info.cgi" => (
                "c0ae571d2c1ce96204f88865e479e697",
                r#"{"minertype":"Antminer S21","system_filesystem_version":"2024-12-09","serial_no":"STOCK123","macaddr":"02:aa:bb:cc:dd:14"}"#,
            ),
            _ => return None,
        };
        request
            .lines()
            .any(|line| {
                let (name, value) = line.split_once(':').unwrap_or_default();
                name.eq_ignore_ascii_case("authorization")
                    && value.trim_start().starts_with("Digest ")
                    && value.contains(&format!("response=\"{digest}\""))
            })
            .then_some(body)
    }

    async fn spawn_mock_server(
        ip: Ipv4Addr,
        responses: Vec<(&'static str, u16, &'static str, &'static str)>,
        unlock_hits: Option<Arc<AtomicUsize>>,
    ) -> std::io::Result<tokio::task::JoinHandle<()>> {
        let listener = tokio::net::TcpListener::bind((IpAddr::V4(ip), 80)).await?;
        Ok(tokio::spawn(async move {
            loop {
                let Ok((mut socket, _)) = listener.accept().await else {
                    break;
                };
                let mut req_buf = [0_u8; 4096];
                let Ok(n) = socket.read(&mut req_buf).await else {
                    continue;
                };
                let req_str = String::from_utf8_lossy(&req_buf[..n]);
                let first_line = req_str.lines().next().unwrap_or("");
                let mut parts = first_line.split_whitespace();
                let req_method = parts.next().unwrap_or("GET");
                let req_path = parts.next().unwrap_or("/");

                let matched = if req_path == "/api/v1/unlock" {
                    if let Some(counter) = &unlock_hits {
                        counter.fetch_add(1, Ordering::SeqCst);
                    }
                    if req_str.contains(r#""pw":"right-pw""#) {
                        ("/api/v1/unlock", 200, "", r#"{"token":"mock-vnish-tok"}"#)
                    } else {
                        ("/api/v1/unlock", 401, "", r#"{"err":"Invalid password"}"#)
                    }
                } else if req_path == "/api/v1/settings" && req_method == "POST" {
                    (
                        "/api/v1/settings",
                        200,
                        "",
                        r#"{"restart_required":true,"reboot_required":false}"#,
                    )
                } else {
                    responses
                        .iter()
                        .find(|(path, _, _, _)| req_path == *path)
                        .copied()
                        .unwrap_or(("", 404, "", "{}"))
                };

                let matched = if matched.2 == STOCK_DIGEST_CHALLENGE {
                    authenticated_stock_body(req_path, &req_str)
                        .map_or(matched, |body| (matched.0, 200, "", body))
                } else {
                    matched
                };
                let resp = format!(
                    "HTTP/1.1 {} OK\r\nContent-Type: application/json\r\n{}Content-Length: {}\r\nConnection: close\r\n\r\n{}",
                    matched.1,
                    matched.2,
                    matched.3.len(),
                    matched.3
                );
                let _ = socket.write_all(resp.as_bytes()).await;
            }
        }))
    }

    #[tokio::test]
    async fn server_rejects_unauthenticated_and_non_loopback_bind() {
        let non_loopback: SocketAddr = "0.0.0.0:8083".parse().unwrap();
        assert!(bind_loopback(non_loopback).await.is_err());

        let listener = bind_loopback("127.0.0.1:0".parse().unwrap()).await.unwrap();
        let port = listener.local_addr().unwrap().port();
        let token = "a".repeat(64);
        let cfg = AgentConfig::for_test(
            vec!["127.0.10.0/24".to_string()],
            vec!["127.0.10.254/32".to_string()],
            "bench-pw",
            "root",
            "root",
        )
        .unwrap();
        let state = ServerState::new(token.clone(), false, Some(cfg));
        tokio::spawn(async move {
            let _ = serve(listener, state).await;
        });

        let (status, body) = send_http(port, "GET", "/health", None, "").await;
        assert_eq!(status, 401);
        assert_eq!(body["error"], "unauthenticated");

        let (status, body) = send_http(port, "GET", "/health", Some("wrong"), "").await;
        assert_eq!(status, 401);
        assert_eq!(body["error"], "unauthenticated");

        let (status, body) = send_http(port, "GET", "/health", Some(&token), "").await;
        assert_eq!(status, 200);
        assert_eq!(body["asic_rs_version"], "0.8.11");

        let (status, body) = send_http(
            port,
            "POST",
            "/identify",
            Some(&token),
            r#"{"address":"127.0.10.254"}"#,
        )
        .await;
        assert_eq!(status, 422);
        assert_eq!(body["error"], "destination_denied");

        let (status, body) = send_http(
            port,
            "POST",
            "/pools/write",
            Some(&token),
            r#"{"address":"127.0.10.10","pools":[{"url":"stratum+tcp://pool.example.invalid:3333","user":"worker.1","pass":"x"}]}"#,
        )
        .await;
        assert_eq!(status, 400);
        assert_eq!(body["error"], "invalid_request");

        let (status, body) = send_http(
            port,
            "POST",
            "/pools/write",
            Some(&token),
            r#"{"address":"127.0.10.10","expected_identity":{},"pools":[{"url":"stratum+tcp://pool.example.invalid:3333","user":"worker.1","pass":"x"}]}"#,
        )
        .await;
        assert_eq!(status, 400);
        assert_eq!(body["error"], "invalid_request");

        let (status, body) = send_http(
            port,
            "POST",
            "/pools/write",
            Some(&token),
            r#"{"address":"127.0.10.10","expected_identity":{"mac":"02:aa:bb:cc:dd:11","extra":"bad"},"pools":[{"url":"stratum+tcp://pool.example.invalid:3333","user":"worker.1","pass":"x"}]}"#,
        )
        .await;
        assert_eq!(status, 400);
        assert_eq!(body["error"], "invalid_request");

        assert!(is_valid_ulid("01J123456789ABCDEFGHJKMNPQ"));
        assert!(!is_valid_ulid("81J123456789ABCDEFGHJKMNPQ"));
        assert!(!is_valid_ulid("short"));

        let _ = test_server_url(port);
    }

    #[tokio::test]
    async fn mock_vnish_and_stock_auth_end_to_end() {
        let vnish_ip = Ipv4Addr::new(127, 0, 10, 11);
        let stock_401_ip = Ipv4Addr::new(127, 0, 10, 12);
        let generic_401_ip = Ipv4Addr::new(127, 0, 10, 13);
        let unlock_hits = Arc::new(AtomicUsize::new(0));

        let vnish_handle = match spawn_mock_server(
            vnish_ip,
            vec![
                ("/", 200, "", "<html>AnthillOS</html>"),
                (
                    "/api/v1/info",
                    200,
                    "",
                    r#"{"miner":"Antminer S21","model":"s21","fw_name":"vnish","build_name":"megaminer","fw_version":"1.3.6","platform":"aml","hr_measure":"GH/s","serial":"SN12345","system":{"network_status":{"mac":"02:aa:bb:cc:dd:11","ip":"127.0.10.11","hostname":"s21-vnish"},"uptime":"10:00"}}"#,
                ),
                ("/api/v1/auth-check", 200, "", r#"{"unlock_timeout":3600}"#),
                ("/api/v1/status", 200, "", r#"{"miner_state":"mining"}"#),
                (
                    "/api/v1/summary",
                    200,
                    "",
                    r#"{"miner":{"hr_realtime":200000,"power_consumption":3500,"miner_status":{"miner_state":"mining"},"cooling":{"fans":[{"id":0,"rpm":4200,"status":"ok"}]},"chains":[{"id":1,"hashrate_rt":66666,"chip_count":108,"pcb_temp":{"min":40,"max":45},"chip_temp":{"min":60,"max":65},"status":{"state":"mining"}}],"pools":[{"id":0,"pool_type":"UserPool","status":"active","url":"stratum+tcp://pool.example.invalid:3333","user":"worker.02aabbccdd11","accepted":12,"rejected":0}]}}"#,
                ),
                (
                    "/api/v1/settings",
                    200,
                    "",
                    r#"{"miner":{"pools":[{"url":"pool.example.invalid:3333","user":"worker.02aabbccdd11","pass":"x"}]}}"#,
                ),
            ],
            Some(unlock_hits.clone()),
        )
        .await
        {
            Ok(h) => h,
            Err(e) if e.kind() == ErrorKind::PermissionDenied => {
                panic!(
                    "binding loopback port 80 failed ({e}): run cargo test in a container or with CAP_NET_BIND_SERVICE / net.ipv4.ip_unprivileged_port_start<=80 so asic-rs MinerFactory can reach mock port-80 miners"
                );
            }
            Err(e) => panic!("bind failed: {e}"),
        };

        let stock_handle = spawn_mock_server(
            stock_401_ip,
            vec![
                (
                    "/",
                    401,
                    "WWW-Authenticate: Digest realm=\"antMiner Configuration\", nonce=\"abc\", qop=\"auth\"\r\n",
                    "Unauthorized",
                ),
                (
                    "/cgi-bin/miner_type.cgi",
                    401,
                    "WWW-Authenticate: Digest realm=\"antMiner Configuration\", nonce=\"abc\", qop=\"auth\"\r\n",
                    "Unauthorized",
                ),
                (
                    "/cgi-bin/get_system_info.cgi",
                    401,
                    "WWW-Authenticate: Digest realm=\"antMiner Configuration\", nonce=\"abc\", qop=\"auth\"\r\n",
                    "Unauthorized",
                ),
            ],
            None,
        )
        .await
        .unwrap();

        let stock_digest_handle = spawn_mock_server(
            Ipv4Addr::new(127, 0, 10, 14),
            vec![
                ("/", 401, STOCK_DIGEST_CHALLENGE, "Unauthorized"),
                (
                    "/cgi-bin/miner_type.cgi",
                    401,
                    STOCK_DIGEST_CHALLENGE,
                    "Unauthorized",
                ),
                (
                    "/cgi-bin/get_system_info.cgi",
                    401,
                    STOCK_DIGEST_CHALLENGE,
                    "Unauthorized",
                ),
            ],
            None,
        )
        .await
        .unwrap();

        let generic_handle = spawn_mock_server(
            generic_401_ip,
            vec![("/", 401, "WWW-Authenticate: Basic realm=\"Router\"\r\n", "Unauthorized")],
            None,
        )
        .await
        .unwrap();

        let listener = bind_loopback("127.0.0.1:0".parse().unwrap()).await.unwrap();
        let port = listener.local_addr().unwrap().port();
        let token = "b".repeat(64);
        let cfg = AgentConfig::for_test(
            vec!["127.0.10.0/24".to_string()],
            vec!["127.0.10.254/32".to_string()],
            "right-pw",
            "root",
            "digest-test-password",
        )
        .unwrap();
        let state = ServerState::new(token.clone(), false, Some(cfg));
        tokio::spawn(async move {
            let _ = serve(listener, state).await;
        });

        // Discovery must remain credential-free before any exact-target identify call.
        let (status, disc) = send_http(
            port,
            "POST",
            "/discover",
            Some(&token),
            r#"{"scope":"127.0.10.11-12","timeout_ms":5000}"#,
        )
        .await;
        assert_eq!(status, 200, "{disc}");
        assert_eq!(disc["truncated"], false);
        assert_eq!(unlock_hits.load(Ordering::SeqCst), 0);
        assert_eq!(disc["miners"][0]["address"], "127.0.10.11");
        assert_eq!(disc["miners"][0]["firmware"], "MegaMiner VNish");
        assert_eq!(disc["miners"][0]["auth_status"], "not_attempted");
        assert_eq!(disc["miners"][0]["mac"], "02:aa:bb:cc:dd:11");
        assert_eq!(disc["miners"][0]["hostname"], "s21-vnish");
        assert_eq!(disc["miners"][0]["version"], "1.3.6");
        assert_eq!(disc["miners"][1]["address"], "127.0.10.12");
        assert_eq!(disc["miners"][1]["auth_status"], "auth_required");

        let (status, filtered) = send_http(
            port,
            "POST",
            "/discover",
            Some(&token),
            r#"{"scope":"127.0.10.11-12","timeout_ms":5000,"excluded":["127.0.10.11"]}"#,
        )
        .await;
        assert_eq!(status, 200, "{filtered}");
        assert_eq!(filtered["miners"].as_array().unwrap().len(), 1);
        assert_eq!(filtered["miners"][0]["address"], "127.0.10.12");
        assert_eq!(unlock_hits.load(Ordering::SeqCst), 0);

        let (status, ident) = send_http(
            port,
            "POST",
            "/identify",
            Some(&token),
            r#"{"address":"127.0.10.11"}"#,
        )
        .await;
        assert_eq!(status, 200, "{ident}");
        assert!(unlock_hits.load(Ordering::SeqCst) >= 1);
        assert_eq!(ident["identity"]["firmware"], "MegaMiner VNish");
        assert_eq!(ident["identity"]["firmware_family"], "vnish");
        assert_eq!(ident["identity"]["distributor"], "megaminer");
        assert_eq!(ident["identity"]["auth_status"], "authenticated");

        let (status, tel) = send_http(
            port,
            "POST",
            "/telemetry",
            Some(&token),
            r#"{"address":"127.0.10.11"}"#,
        )
        .await;
        assert_eq!(status, 200, "{tel}");
        assert_eq!(tel["telemetry"]["hashrate_ths"], 200.0);
        assert_eq!(tel["telemetry"]["power_w"], 3500.0);
        assert_eq!(tel["telemetry"]["fans_rpm"], json!([4200]));
        assert_eq!(tel["telemetry"]["boards"][0]["reported_state"], "active");
        assert_eq!(tel["telemetry"]["adapter"], "asic-rs-0.8.11");

        let (status, pools) = send_http(
            port,
            "POST",
            "/pools/read",
            Some(&token),
            r#"{"address":"127.0.10.11"}"#,
        )
        .await;
        assert_eq!(status, 200, "{pools}");
        assert_eq!(pools["pools"][0]["user"], "worker.02aabbccdd11");

        let (status, mismatch_write) = send_http(
            port,
            "POST",
            "/pools/write",
            Some(&token),
            r#"{"address":"127.0.10.11","expected_identity":{"mac":"02:aa:bb:cc:dd:ff"},"pools":[{"url":"stratum+tcp://pool.example.invalid:3333","user":"worker.02aabbccdd11","pass":"x"}]}"#,
        )
        .await;
        assert_eq!(status, 422, "{mismatch_write}");
        assert_eq!(mismatch_write["error"], "identity_changed");

        let (status, ok_write) = send_http(
            port,
            "POST",
            "/pools/write",
            Some(&token),
            r#"{"address":"127.0.10.11","expected_identity":{"mac":"02:aa:bb:cc:dd:11","firmware_family":"vnish"},"pools":[{"url":"stratum+tcp://pool.example.invalid:3333","user":"worker.02aabbccdd11","pass":"x"}]}"#,
        )
        .await;
        assert_eq!(status, 200, "{ok_write}");
        assert_eq!(ok_write["applied"], true);

        let (status, stock) = send_http(
            port,
            "POST",
            "/identify",
            Some(&token),
            r#"{"address":"127.0.10.14"}"#,
        )
        .await;
        assert_eq!(status, 200, "{stock}");
        assert_eq!(stock["identity"]["model"], "S21");
        assert_eq!(stock["identity"]["firmware"], "AntMiner Stock");
        assert_eq!(stock["identity"]["serial"], "STOCK123");
        assert_eq!(stock["identity"]["auth_status"], "authenticated");

        let (status, denied_auth) = send_http(
            port,
            "POST",
            "/identify",
            Some(&token),
            r#"{"address":"127.0.10.12"}"#,
        )
        .await;
        assert_eq!(status, 422, "{denied_auth}");
        assert_eq!(denied_auth["error"], "auth_failed");

        let (status, non_miner) = send_http(
            port,
            "POST",
            "/identify",
            Some(&token),
            r#"{"address":"127.0.10.13"}"#,
        )
        .await;
        assert_eq!(status, 422, "{non_miner}");
        assert_eq!(non_miner["error"], "unknown_firmware");

        // Wrong VNish password must return auth_failed too.
        let wrong_cfg = AgentConfig::for_test(
            vec!["127.0.10.0/24".to_string()],
            vec!["127.0.10.254/32".to_string()],
            "wrong-pw",
            "root",
            "wrong-pw",
        )
        .unwrap();
        let listener2 = bind_loopback("127.0.0.1:0".parse().unwrap()).await.unwrap();
        let port2 = listener2.local_addr().unwrap().port();
        tokio::spawn(async move {
            let _ = serve(
                listener2,
                ServerState::new("b".repeat(64), false, Some(wrong_cfg)),
            )
            .await;
        });
        let (status2, vnish_bad) = send_http(
            port2,
            "POST",
            "/identify",
            Some(&"b".repeat(64)),
            r#"{"address":"127.0.10.11"}"#,
        )
        .await;
        assert_eq!(status2, 422, "{vnish_bad}");
        assert_eq!(vnish_bad["error"], "auth_failed");

        vnish_handle.abort();
        stock_handle.abort();
        stock_digest_handle.abort();
        generic_handle.abort();
    }
}
