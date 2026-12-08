use std::collections::HashSet;
use std::net::{IpAddr, Ipv4Addr, SocketAddr};
use std::time::{Duration, Instant};

use asic_rs::MinerFactory;
use asic_rs::core::config::pools::{PoolConfig, PoolGroupConfig};
use asic_rs::core::data::command::MinerCommand;
use asic_rs::core::data::hashrate::HashRateUnit;
use asic_rs::core::data::miner::MinerData;
use asic_rs::core::data::pool::PoolURL;
use asic_rs::core::traits::identification::FirmwareIdentification;
use asic_rs::core::traits::identification::WebResponse;
use asic_rs::core::traits::miner::{Miner, MinerAuth};
use asic_rs::core::util::send_web_command_on_port;
use asic_rs::factory::default_firmware_registry;
use asic_rs::vnish::firmware::VnishFirmware;
use futures::{StreamExt, stream};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tokio::net::TcpStream;
use tokio::time::timeout;

use crate::admission::MAX_DISCOVERY_ADDRESSES;
use crate::config::AgentConfig;
use crate::server::utc_now;

const DISCOVER_CONCURRENCY: usize = 256;
const DISCOVER_CONNECT_MS: u64 = 450;
const DISCOVER_WEB_PROBE_MS: u64 = 1200;
const DEFAULT_OP_TIMEOUT_MS: u64 = 10_000;
const MAX_OP_TIMEOUT_MS: u64 = 30_000;
const MINER_PORTS: [u16; 4] = [80, 4028, 4029, 8889];
const ADAPTER_VERSION: &str = "asic-rs-0.8.11";
const MAX_RAW_EVIDENCE_BYTES: usize = 16 * 1024;
const MAX_TELEMETRY_MESSAGES: usize = 32;
const VNISH_MODEL_FALLBACK_MS: u64 = 1500;

#[derive(Debug)]
pub enum AgentError {
    Unauthenticated,
    InvalidRequest,
    InvalidAddress,
    InvalidScope,
    RangeTooLarge,
    DestinationDenied,
    AuthFailed,
    MinerUnavailable,
    NetworkUnreachable,
    UnknownFirmware,
    IdentityChanged,
    PoolsConfigUnsupported,
    PoolWriteFailed,
    PoolReadbackMismatch,
    Timeout,
    InternalError,
}

impl AgentError {
    pub fn code(&self) -> &'static str {
        match self {
            Self::Unauthenticated => "unauthenticated",
            Self::InvalidRequest => "invalid_request",
            Self::InvalidAddress => "invalid_address",
            Self::InvalidScope => "invalid_scope",
            Self::RangeTooLarge => "range_too_large",
            Self::DestinationDenied => "destination_denied",
            Self::AuthFailed => "auth_failed",
            Self::MinerUnavailable => "miner_unavailable",
            Self::NetworkUnreachable => "network_unreachable",
            Self::UnknownFirmware => "unknown_firmware",
            Self::IdentityChanged => "identity_changed",
            Self::PoolsConfigUnsupported => "pools_config_unsupported",
            Self::PoolWriteFailed => "pool_write_failed",
            Self::PoolReadbackMismatch => "pool_readback_mismatch",
            Self::Timeout => "timeout",
            Self::InternalError => "agent_internal_error",
        }
    }

    pub fn http_status(&self) -> u16 {
        match self {
            Self::Unauthenticated => 401,
            Self::InvalidRequest => 400,
            _ => 422,
        }
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct DiscoveredMiner {
    pub address: String,
    pub reachable: bool,
    pub mac: Option<String>,
    pub make: String,
    pub model: String,
    pub firmware: String,
    pub firmware_family: String,
    pub distributor: Option<String>,
    pub version: Option<String>,
    pub hostname: Option<String>,
    pub serial: Option<String>,
    pub control_board: Option<String>,
    pub auth_status: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct DiscoverResult {
    pub miners: Vec<DiscoveredMiner>,
    pub truncated: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct IdentifyResult {
    pub address: String,
    pub make: String,
    pub model: String,
    pub firmware: String,
    pub firmware_family: String,
    pub distributor: Option<String>,
    pub version: Option<String>,
    pub mac: Option<String>,
    pub serial: Option<String>,
    pub hostname: Option<String>,
    pub control_board: Option<String>,
    pub supports_pools_config: bool,
    pub auth_status: String,
    pub evidence_format: String,
    pub raw_evidence: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BoardTelemetry {
    pub chain: u16,
    pub position: u8,
    pub chips: Option<u16>,
    pub expected_chips: Option<u16>,
    pub temperature_c: Option<f64>,
    pub chip_temp_c: Option<f64>,
    pub inlet_chip_temp_c: Option<f64>,
    pub outlet_chip_temp_c: Option<f64>,
    pub pcb_temp_c: Option<f64>,
    pub hashrate_ths: Option<f64>,
    pub expected_hashrate_ths: Option<f64>,
    pub active: Option<bool>,
    pub tuned: Option<bool>,
    pub reported_state: Option<String>,
    pub reported_fault: Option<String>,
    pub serial: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct FanTelemetry {
    pub id: i16,
    pub rpm: Option<u32>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PoolStatusTelemetry {
    pub position: Option<u16>,
    pub url: Option<String>,
    pub user: Option<String>,
    pub active: Option<bool>,
    pub alive: Option<bool>,
    pub accepted: Option<u64>,
    pub rejected: Option<u64>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct MessageTelemetry {
    pub timestamp: u32,
    pub code: u64,
    pub severity: String,
    pub message: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct TelemetryResult {
    pub address: String,
    pub make: String,
    pub model: String,
    pub firmware: String,
    pub firmware_family: String,
    pub firmware_version: Option<String>,
    pub firmware_build: Option<String>,
    pub api_version: Option<String>,
    pub mac: Option<String>,
    pub serial: Option<String>,
    pub hostname: Option<String>,
    pub control_board: Option<String>,
    pub hashrate_ths: Option<f64>,
    pub expected_hashrate_ths: Option<f64>,
    pub power_w: Option<f64>,
    pub efficiency: Option<f64>,
    pub average_temperature_c: Option<f64>,
    pub fluid_temperature_c: Option<f64>,
    pub outlet_fluid_temperature_c: Option<f64>,
    pub uptime_seconds: Option<u64>,
    pub is_mining: bool,
    pub operating_state: Option<String>,
    pub reported_state: String,
    pub accepted: Option<u64>,
    pub rejected: Option<u64>,
    pub boards: Vec<BoardTelemetry>,
    pub fans: Vec<FanTelemetry>,
    pub fans_rpm: Vec<u32>,
    pub pools: Vec<PoolStatusTelemetry>,
    pub messages: Vec<MessageTelemetry>,
    pub messages_truncated: bool,
    pub supports_pools_config: bool,
    pub adapter: String,
    pub compatibility: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PoolEntryRead {
    pub group: String,
    pub quota: u32,
    pub position: usize,
    pub url: String,
    pub user: String,
    pub has_password: bool,
}

#[derive(Clone, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct PoolWriteItem {
    pub url: String,
    pub user: String,
    pub pass: String,
}

impl std::fmt::Debug for PoolWriteItem {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PoolWriteItem")
            .field("url", &self.url)
            .field("user", &self.user)
            .field("pass", &"[redacted]")
            .finish()
    }
}

#[derive(Debug, Clone, Serialize, Deserialize, Default)]
#[serde(deny_unknown_fields)]
pub struct ExpectedIdentity {
    pub mac: Option<String>,
    pub serial: Option<String>,
    pub model: Option<String>,
    pub firmware_family: Option<String>,
}

fn build_discovery_factory() -> MinerFactory {
    MinerFactory::new().with_nofile_adjustment(false)
}

pub fn build_factory(config: &AgentConfig) -> MinerFactory {
    let mut factory = build_discovery_factory();

    if !config.vnish_password.is_empty() {
        match factory
            .clone()
            .with_firmware_discovery_auth_by_name("VNish", MinerAuth::new("", &config.vnish_password))
        {
            Ok(updated) => factory = updated,
            Err(_) => eprintln!(
                "{}",
                json!({
                    "at": utc_now(),
                    "asic_rs_action": "config_warning",
                    "firmware": "VNish",
                })
            ),
        }
    }

    match factory.clone().with_firmware_discovery_auth_by_name(
        "AntMiner Stock",
        MinerAuth::new(&config.stock_username, &config.stock_password),
    ) {
        Ok(updated) => factory = updated,
        Err(_) => eprintln!(
            "{}",
            json!({
                "at": utc_now(),
                "asic_rs_action": "config_warning",
                "firmware": "AntMiner Stock",
            })
        ),
    }

    for (firmware, cred) in &config.firmware_auth {
        let auth = if let Some(token) = &cred.token {
            MinerAuth::from_token(token)
        } else if let Some(password) = &cred.password {
            MinerAuth::new(&cred.username, password)
        } else {
            continue;
        };
        match factory
            .clone()
            .with_firmware_discovery_auth_by_name(firmware, auth)
        {
            Ok(updated) => factory = updated,
            Err(_) => eprintln!(
                "{}",
                json!({
                    "at": utc_now(),
                    "asic_rs_action": "config_warning",
                    "error": "ignored_unknown_firmware_auth",
                    "firmware": firmware,
                })
            ),
        }
    }

    factory
}

pub(crate) fn clamp_timeout(timeout_ms: Option<u64>) -> Duration {
    Duration::from_millis(
        timeout_ms
            .unwrap_or(DEFAULT_OP_TIMEOUT_MS)
            .clamp(500, MAX_OP_TIMEOUT_MS),
    )
}

fn write_timeout(timeout_ms: Option<u64>) -> Result<Duration, AgentError> {
    match timeout_ms {
        Some(0) => Err(AgentError::Timeout),
        Some(ms) => Ok(Duration::from_millis(ms.min(MAX_OP_TIMEOUT_MS))),
        None => Ok(Duration::from_millis(25_000)),
    }
}

fn remaining_or_timeout(deadline: Instant) -> Result<Duration, AgentError> {
    deadline
        .checked_duration_since(Instant::now())
        .filter(|d| !d.is_zero())
        .ok_or(AgentError::Timeout)
}

pub async fn discover_scope(
    config: &AgentConfig,
    scope: &str,
    timeout_ms: Option<u64>,
) -> Result<DiscoverResult, AgentError> {
    let targets = config
        .admission
        .admit_scope(scope, MAX_DISCOVERY_ADDRESSES)?;
    let deadline = Instant::now() + clamp_timeout(timeout_ms);
    discover_targets(targets, deadline, None).await
}

pub async fn discover_targets(
    targets: Vec<Ipv4Addr>,
    deadline: Instant,
    run_id: Option<&str>,
) -> Result<DiscoverResult, AgentError> {
    remaining_or_timeout(deadline)?;

    let target_count = targets.len();
    let mut stream = stream::iter(targets)
        .map(|ip| async move {
            let started = Instant::now();
            if let Some(run_id) = run_id {
                eprintln!(
                    "{}",
                    json!({
                        "at": utc_now(),
                        "run_id": run_id,
                        "discovery_action": "request",
                        "address": ip,
                    })
                );
            }
            let result = probe_discovery_target(ip).await;
            if let Some(run_id) = run_id {
                eprintln!(
                    "{}",
                    json!({
                        "at": utc_now(),
                        "run_id": run_id,
                        "discovery_action": "response",
                        "address": ip,
                        "matched": matches!(&result, Ok(Some(_))),
                        "network_unreachable": result.is_err(),
                        "elapsed_ms": started.elapsed().as_millis(),
                    })
                );
            }
            result
        })
        .buffer_unordered(DISCOVER_CONCURRENCY);

    let mut miners = Vec::new();
    let mut truncated = false;
    let mut network_failures = 0;
    loop {
        let Some(remaining) = deadline
            .checked_duration_since(Instant::now())
            .filter(|d| !d.is_zero())
        else {
            truncated = true;
            break;
        };

        match timeout(remaining, stream.next()).await {
            Ok(Some(Ok(Some(miner)))) => miners.push(miner),
            Ok(Some(Ok(None))) => {}
            Ok(Some(Err(()))) => network_failures += 1,
            Ok(None) => break,
            Err(_) => {
                truncated = true;
                break;
            }
        }
    }

    if target_count > 0 && network_failures == target_count {
        return Err(AgentError::NetworkUnreachable);
    }
    miners.sort_by_key(|m| m.address.parse::<Ipv4Addr>().map(u32::from).unwrap_or(0));
    Ok(DiscoverResult { miners, truncated })
}

async fn probe_discovery_target(ip: Ipv4Addr) -> Result<Option<DiscoveredMiner>, ()> {
    let ip_addr = IpAddr::V4(ip);
    match timeout(
        Duration::from_millis(DISCOVER_CONNECT_MS),
        TcpStream::connect(SocketAddr::new(ip_addr, 80)),
    )
    .await
    {
        Ok(Ok(_)) => {}
        Ok(Err(error))
            if matches!(
                error.kind(),
                std::io::ErrorKind::NetworkDown | std::io::ErrorKind::NetworkUnreachable
            ) =>
        {
            return Err(());
        }
        _ => return Ok(None),
    }

    // The miner factory can use firmware default credentials. These asic-rs
    // reads use literal addresses, send no credentials, and follow no redirects.
    let read = |path| {
        timeout(
            Duration::from_millis(DISCOVER_WEB_PROBE_MS),
            send_web_command_on_port(&ip_addr, path, 80),
        )
    };
    let (vnish, stock) = tokio::join!(read("/api/v1/info"), read("/cgi-bin/get_system_info.cgi"));
    for (reply, family) in [(vnish, "vnish"), (stock, "stock")] {
        if let Ok(Some((body, _, status))) = reply
            && status.is_success()
            && body.len() <= MAX_RAW_EVIDENCE_BYTES
            && let Ok(info) = serde_json::from_str::<Value>(&body)
            && let Some(miner) = discovery_identity(ip, family, &info)
        {
            return Ok(Some(miner));
        }
    }

    // If port 80 is open and returns an unauthenticated 401/403 miner web challenge
    // (for example stock AntMiner with closed cgminer 4028), surface auth_required.
    if let Ok(Some((body, headers, status))) = read("/").await
        && body.len() <= MAX_RAW_EVIDENCE_BYTES
        && (status.as_u16() == 401 || status.as_u16() == 403)
    {
        let auth_header = headers
            .get("www-authenticate")
            .and_then(|v| v.to_str().ok())
            .unwrap_or("");
        let web_resp = WebResponse {
            body: &body,
            auth_header,
            algo_header: "",
            redirect_header: "",
            status: status.as_u16(),
        };
        let registry = default_firmware_registry();
        if let Some(fw) = registry.iter().find(|fw| fw.identify_web(&web_resp)) {
            let fw_name = fw.to_string();
            return Ok(Some(DiscoveredMiner {
                address: ip.to_string(),
                reachable: true,
                mac: None,
                make: "Unknown".to_string(),
                model: "Authentication required".to_string(),
                firmware: fw_name.clone(),
                firmware_family: normalize_firmware_family(&fw_name),
                distributor: None,
                version: None,
                hostname: None,
                serial: None,
                control_board: None,
                auth_status: "auth_required".to_string(),
            }));
        }
    }

    Ok(None)
}

fn discovery_identity(ip: Ipv4Addr, family: &str, info: &Value) -> Option<DiscoveredMiner> {
    let (model, firmware, version, mac, hostname, distributor) = if family == "vnish" {
        let name = non_empty_str(info.get("fw_name"))?;
        let version = non_empty_str(info.get("fw_version"))?;
        let network = info.pointer("/system/network_status");
        if !name.eq_ignore_ascii_case("vnish")
            || network
                .and_then(|value| value.get("ip"))
                .is_some_and(|address| address.as_str().and_then(|ip| ip.parse().ok()) != Some(ip))
        {
            return None;
        }
        let distributor = vnish_distributor(info);
        let firmware = if distributor
            .as_deref()
            .is_some_and(|name| name.eq_ignore_ascii_case("megaminer"))
        {
            "MegaMiner VNish"
        } else {
            "VNish"
        };
        (
            non_empty_str(info.get("miner")).or_else(|| non_empty_str(info.get("model")))?,
            firmware,
            version,
            non_empty_str(network.and_then(|value| value.get("mac"))),
            non_empty_str(network.and_then(|value| value.get("hostname"))),
            distributor,
        )
    } else {
        let model = non_empty_str(info.get("minertype"))?;
        let version = non_empty_str(info.get("system_filesystem_version"))?;
        let mac = non_empty_str(info.get("macaddr"))?;
        // Stock replies can omit firmware labels. Require a Bitmain product
        // build and reject contradictory labels when they are present.
        let model_key = model.to_ascii_lowercase();
        let product = model_key.strip_prefix("antminer ")?;
        let (release, build) = version.strip_prefix("FR-")?.split_once('(')?;
        let digits =
            |part: &str| !part.is_empty() && part.bytes().all(|byte| byte.is_ascii_digit());
        let (date, build_product) = build.strip_suffix(')')?.split_once('-')?;
        if !(2..=3).contains(&release.split('.').count())
            || !release.split('.').all(digits)
            || date.len() != 6
            || !digits(date)
            || normalize_model_key(product).replace(' ', "") != build_product.to_ascii_lowercase()
            || info.get("make").is_some_and(|value| {
                !value
                    .as_str()
                    .is_some_and(|name| name.eq_ignore_ascii_case("bitmain"))
            })
            || ["fw_name", "firmware", "firmware_family"]
                .into_iter()
                .any(|field| {
                    info.get(field).is_some_and(|value| {
                        !value.as_str().is_some_and(|name| {
                            ["stock", "bitmain", "bitmain stock", "antminer stock"]
                                .iter()
                                .any(|stock| name.eq_ignore_ascii_case(stock))
                        })
                    })
                })
        {
            return None;
        }
        (
            model,
            "Stock",
            version,
            Some(mac),
            non_empty_str(info.get("hostname")),
            None,
        )
    };

    let mac = mac.filter(|address| {
        address.len() == 17
            && address != "00:00:00:00:00:00"
            && address.as_bytes()[1].is_ascii_hexdigit()
            && !b"13579bBdDfF".contains(&address.as_bytes()[1])
            && address.bytes().enumerate().all(|(index, byte)| {
                if index % 3 == 2 {
                    byte == b':'
                } else {
                    byte.is_ascii_hexdigit()
                }
            })
    });
    if family == "stock" && mac.is_none() {
        return None;
    }

    Some(DiscoveredMiner {
        address: ip.to_string(),
        reachable: true,
        mac: mac.map(|address| address.to_ascii_lowercase()),
        make: "Bitmain".to_string(),
        model,
        firmware: firmware.to_string(),
        firmware_family: family.to_string(),
        distributor,
        version: Some(version),
        hostname,
        serial: if family == "vnish" {
            non_empty_str(info.get("serial"))
        } else {
            non_empty_str(info.get("serial_no"))
                .or_else(|| non_empty_str(info.get("serinum")))
        },
        control_board: None,
        auth_status: "not_attempted".to_string(),
    })
}

pub async fn identify_miner(
    config: &AgentConfig,
    raw_address: &str,
    timeout_ms: Option<u64>,
) -> Result<IdentifyResult, AgentError> {
    let ip = config.admission.admit_single(raw_address)?;
    let deadline = Instant::now() + clamp_timeout(timeout_ms);
    let factory = build_factory(config).with_identification_timeout(Duration::from_millis(4500));

    let (_miner, identify, _) = resolve_authenticated_miner(&factory, config, ip, deadline).await?;
    Ok(identify)
}

pub async fn telemetry_miner(
    config: &AgentConfig,
    raw_address: &str,
    timeout_ms: Option<u64>,
) -> Result<TelemetryResult, AgentError> {
    let ip = config.admission.admit_single(raw_address)?;
    let deadline = Instant::now() + clamp_timeout(timeout_ms);
    let factory = build_factory(config).with_identification_timeout(Duration::from_millis(4500));

    let (miner, identify, initial_data) =
        resolve_authenticated_miner(&factory, config, ip, deadline).await?;
    let data = match initial_data {
        Some(data) => data,
        None => {
            timeout(remaining_or_timeout(deadline)?, miner.get_data_checked())
                .await
                .map_err(|_| AgentError::Timeout)?
                .map_err(|err| {
                    if is_auth_message(&err.to_string()) {
                        AgentError::AuthFailed
                    } else {
                        AgentError::MinerUnavailable
                    }
                })?
                .data
        }
    };

    Ok(map_telemetry(
        &identify,
        &data,
        miner.supports_pools_config(),
    ))
}

pub async fn read_pools(
    config: &AgentConfig,
    raw_address: &str,
    timeout_ms: Option<u64>,
) -> Result<Vec<PoolEntryRead>, AgentError> {
    let ip = config.admission.admit_single(raw_address)?;
    let deadline = Instant::now() + clamp_timeout(timeout_ms);
    let factory = build_factory(config).with_identification_timeout(Duration::from_millis(4500));

    let (miner, identify, _) = resolve_authenticated_miner(&factory, config, ip, deadline).await?;
    read_pools_from_miner(miner.as_ref(), &identify, deadline).await
}

pub async fn write_pools(
    config: &AgentConfig,
    raw_address: &str,
    expected: &ExpectedIdentity,
    pools: &[PoolWriteItem],
    timeout_ms: Option<u64>,
) -> Result<Vec<PoolEntryRead>, AgentError> {
    let ip = config.admission.admit_single(raw_address)?;
    validate_expected_identity_shape(expected)?;
    if pools.is_empty() || pools.len() > 8 {
        return Err(AgentError::InvalidRequest);
    }
    for p in pools {
        let url = p.url.trim();
        let user = p.user.trim();
        if url.is_empty()
            || url.len() > 255
            || user.is_empty()
            || user.len() > 255
            || p.pass.len() > 255
            || url.contains(['\r', '\n'])
            || user.contains(['\r', '\n'])
            || p.pass.contains(['\r', '\n'])
        {
            return Err(AgentError::InvalidRequest);
        }
    }

    let budget = write_timeout(timeout_ms)?;
    let deadline = Instant::now() + budget;
    let factory = build_factory(config)
        .with_identification_timeout(budget.min(Duration::from_millis(4500)));

    let (miner, identify, _) = resolve_authenticated_miner(&factory, config, ip, deadline).await?;
    assert_expected_identity(&identify, expected)?;

    if !miner.supports_pools_config() {
        return Err(AgentError::PoolsConfigUnsupported);
    }

    let group = PoolGroupConfig {
        name: "default".to_string(),
        quota: 1,
        pools: pools
            .iter()
            .map(|p| PoolConfig {
                url: PoolURL::from(p.url.trim().to_string()),
                username: p.user.trim().to_string(),
                password: p.pass.clone(),
            })
            .collect(),
    };

    let applied = timeout(
        remaining_or_timeout(deadline)?,
        miner.set_pools_config(vec![group]),
    )
    .await
    .map_err(|_| AgentError::Timeout)?
    .map_err(|err| classify_miner_error(&err, AgentError::PoolWriteFailed))?;

    if !applied {
        return Err(AgentError::PoolWriteFailed);
    }

    let readback = read_pools_from_miner(miner.as_ref(), &identify, deadline).await?;
    verify_pool_readback(pools, &readback)?;

    // Confirm identity did not swap after the mutation.
    let (_, after, _) = resolve_authenticated_miner(&factory, config, ip, deadline).await?;
    assert_expected_identity(&after, expected)?;

    Ok(readback)
}

async fn read_pools_from_miner(
    miner: &dyn Miner,
    identify: &IdentifyResult,
    deadline: Instant,
) -> Result<Vec<PoolEntryRead>, AgentError> {
    if !miner.supports_pools_config() {
        return Err(AgentError::PoolsConfigUnsupported);
    }

    let groups = timeout(remaining_or_timeout(deadline)?, miner.get_pools_config())
        .await
        .map_err(|_| AgentError::Timeout)?
        .map_err(|err| classify_miner_error(&err, AgentError::MinerUnavailable))?;

    let mut result = flatten_pool_groups(&groups);

    // VNish 1.3.x masks pool usernames as "*****" on unauthenticated /summary.
    // When needed, query authenticated /api/v1/settings through asic-rs APIClient.
    if identify.firmware_family == "vnish"
        && (result.is_empty() || result.iter().any(|p| p.user == "*****"))
        && let Ok(Ok(settings)) = timeout(
            remaining_or_timeout(deadline)?,
            miner.get_api_result(&MinerCommand::WebAPI {
                command: "settings",
                parameters: None,
            }),
        )
        .await
        && let Some(arr) = settings.pointer("/miner/pools").and_then(Value::as_array)
    {
        result = arr
            .iter()
            .enumerate()
            .filter_map(|(idx, item)| {
                let url = item.get("url").and_then(Value::as_str)?;
                let user = item.get("user").and_then(Value::as_str).unwrap_or("");
                let has_password = item
                    .get("pass")
                    .and_then(Value::as_str)
                    .is_some_and(|p| !p.is_empty());
                Some(PoolEntryRead {
                    group: "default".to_string(),
                    quota: 1,
                    position: idx,
                    url: PoolURL::from(url.to_string()).to_string(),
                    user: user.to_string(),
                    has_password,
                })
            })
            .collect();
    }

    Ok(result)
}

fn flatten_pool_groups(groups: &[PoolGroupConfig]) -> Vec<PoolEntryRead> {
    let mut entries = Vec::new();
    for group in groups {
        for (idx, pool) in group.pools.iter().enumerate() {
            entries.push(PoolEntryRead {
                group: if group.name.is_empty() {
                    "default".to_string()
                } else {
                    group.name.clone()
                },
                quota: group.quota,
                position: idx,
                url: pool.url.to_string(),
                user: pool.username.clone(),
                has_password: !pool.password.is_empty(),
            });
        }
    }
    entries
}

fn verify_pool_readback(
    expected: &[PoolWriteItem],
    actual: &[PoolEntryRead],
) -> Result<(), AgentError> {
    if actual.len() != expected.len() {
        return Err(AgentError::PoolReadbackMismatch);
    }
    for (want, got) in expected.iter().zip(actual.iter()) {
        let want_url = PoolURL::from(want.url.trim().to_string())
            .to_string()
            .to_lowercase();
        let got_url = PoolURL::from(got.url.clone()).to_string().to_lowercase();
        if want_url != got_url || want.user.trim() != got.user {
            return Err(AgentError::PoolReadbackMismatch);
        }
    }
    Ok(())
}

fn validate_expected_identity_shape(expected: &ExpectedIdentity) -> Result<(), AgentError> {
    for value in [
        expected.mac.as_deref(),
        expected.serial.as_deref(),
        expected.model.as_deref(),
        expected.firmware_family.as_deref(),
    ]
    .into_iter()
    .flatten()
    {
        if value.trim().is_empty() {
            return Err(AgentError::InvalidRequest);
        }
    }

    if expected.mac.is_none() && expected.serial.is_none() {
        return Err(AgentError::InvalidRequest);
    }

    Ok(())
}

fn assert_expected_identity(
    actual: &IdentifyResult,
    expected: &ExpectedIdentity,
) -> Result<(), AgentError> {
    validate_expected_identity_shape(expected)?;

    if let Some(exp_mac) = expected.mac.as_deref().map(str::trim) {
        match &actual.mac {
            Some(act_mac) if act_mac.eq_ignore_ascii_case(exp_mac) => {}
            _ => return Err(AgentError::IdentityChanged),
        }
    }
    if let Some(exp_serial) = expected.serial.as_deref().map(str::trim) {
        match &actual.serial {
            Some(act_serial) if act_serial.eq_ignore_ascii_case(exp_serial) => {}
            _ => return Err(AgentError::IdentityChanged),
        }
    }
    if let Some(exp_family) = expected.firmware_family.as_deref().map(str::trim)
        && !actual.firmware_family.eq_ignore_ascii_case(exp_family)
    {
        return Err(AgentError::IdentityChanged);
    }
    if let Some(exp_model) = expected.model.as_deref().map(str::trim)
        && normalize_model_key(&actual.model) != normalize_model_key(exp_model)
    {
        return Err(AgentError::IdentityChanged);
    }
    Ok(())
}

async fn resolve_authenticated_miner(
    factory: &MinerFactory,
    config: &AgentConfig,
    ip: Ipv4Addr,
    deadline: Instant,
) -> Result<(Box<dyn Miner>, IdentifyResult, Option<MinerData>), AgentError> {
    let ip_addr = IpAddr::V4(ip);

    let miner_opt = timeout(remaining_or_timeout(deadline)?, factory.get_miner(ip_addr))
        .await
        .map_err(|_| AgentError::Timeout)?
        .map_err(|_| AgentError::MinerUnavailable)?;

    let mut miner = match miner_opt {
        Some(miner) => miner,
        None => {
            return resolve_unmatched_host(config, ip, deadline).await;
        }
    };

    let info = miner.get_device_info();
    let firmware_family = normalize_firmware_family(&info.firmware);

    if firmware_family == "vnish" {
        // Trigger VNish unlock through asic-rs APIClient before reading info/data,
        // and fail closed on any auth-check error instead of falling back to public endpoints.
        timeout(
            remaining_or_timeout(deadline)?,
            miner.get_api_result(&MinerCommand::WebAPI {
                command: "auth-check",
                parameters: None,
            }),
        )
        .await
        .map_err(|_| AgentError::Timeout)?
        .map_err(|err| classify_miner_error(&err, AgentError::MinerUnavailable))?;

        let raw_info = timeout(
            remaining_or_timeout(deadline)?,
            miner.get_api_result(&MinerCommand::WebAPI {
                command: "info",
                parameters: None,
            }),
        )
        .await
        .map_err(|_| AgentError::Timeout)?
        .map_err(|err| classify_miner_error(&err, AgentError::MinerUnavailable))?;

        let sanitized_info = sanitize_vnish_info(&raw_info);
        let distributor = vnish_distributor(&raw_info);

        let mut serial = non_empty_str(raw_info.get("serial"));
        if serial.is_none()
            && let Ok(remaining) = remaining_or_timeout(deadline)
            && let Ok(Ok(model_info)) = timeout(
                remaining.min(Duration::from_millis(VNISH_MODEL_FALLBACK_MS)),
                miner.get_api_result(&MinerCommand::WebAPI {
                    command: "model",
                    parameters: None,
                }),
            )
            .await
        {
            serial = non_empty_str(model_info.get("serial"));
        }

        let identify = IdentifyResult {
            address: ip.to_string(),
            make: info.make,
            model: info.model,
            firmware: if distributor
                .as_deref()
                .is_some_and(|b| b.eq_ignore_ascii_case("megaminer"))
            {
                "MegaMiner VNish".to_string()
            } else {
                info.firmware
            },
            firmware_family,
            distributor,
            version: non_empty_str(raw_info.get("fw_version")),
            mac: non_empty_str(raw_info.pointer("/system/network_status/mac"))
                .map(|s| s.to_lowercase()),
            serial,
            hostname: non_empty_str(raw_info.pointer("/system/network_status/hostname")),
            control_board: non_empty_str(raw_info.get("platform")),
            supports_pools_config: miner.supports_pools_config(),
            auth_status: "authenticated".to_string(),
            evidence_format: "vnish-info".to_string(),
            raw_evidence: bounded_json(&sanitized_info),
        };
        return Ok((miner, identify, None));
    }

    if info.firmware == "AntMiner Stock" {
        // AntMinerStockFirmware::build_miner falls back to RPC 4028 if Digest fails.
        // Force authenticated web verification here so wrong credentials surface as auth_failed.
        let sys_info = timeout(
            remaining_or_timeout(deadline)?,
            miner.get_api_result(&MinerCommand::WebAPI {
                command: "get_system_info",
                parameters: None,
            }),
        )
        .await
        .map_err(|_| AgentError::Timeout)?
        .map_err(|err| classify_miner_error(&err, AgentError::MinerUnavailable))?;

        let sanitized = sanitize_bitmain_system_info(&sys_info);

        let identify = IdentifyResult {
            address: ip.to_string(),
            make: info.make,
            model: info.model,
            firmware: info.firmware,
            firmware_family,
            distributor: None,
            version: non_empty_str(sys_info.get("system_filesystem_version")),
            mac: non_empty_str(sys_info.get("macaddr")).map(|s| s.to_lowercase()),
            serial: non_empty_str(sys_info.get("serial_no"))
                .or_else(|| non_empty_str(sys_info.get("serinum"))),
            hostname: non_empty_str(sys_info.get("hostname")),
            control_board: non_empty_str(sys_info.get("system_logic_version")),
            supports_pools_config: miner.supports_pools_config(),
            auth_status: "authenticated".to_string(),
            evidence_format: "bitmain-system-info".to_string(),
            raw_evidence: bounded_json(&sanitized),
        };
        return Ok((miner, identify, None));
    }

    // All other firmwares supported by asic-rs (Braiins, LuxOS, WhatsMiner, Avalon, etc.).
    let checked = timeout(remaining_or_timeout(deadline)?, miner.get_data_checked())
        .await
        .map_err(|_| AgentError::Timeout)?;

    let data = match checked {
        Ok(checked) => checked.data,
        Err(err) => {
            if is_auth_message(&err.to_string()) {
                return Err(AgentError::AuthFailed);
            }
            if miner.supports_pools_config()
                && let Err(pool_err) =
                    timeout(remaining_or_timeout(deadline)?, miner.get_pools_config())
                        .await
                        .map_err(|_| AgentError::Timeout)?
                && is_auth_error(&pool_err)
            {
                return Err(AgentError::AuthFailed);
            }
            return Err(AgentError::MinerUnavailable);
        }
    };

    let control_board = data
        .control_board_version
        .as_ref()
        .map(|c| c.name.clone());
    let evidence = json!({
        "make": info.make,
        "model": info.model,
        "firmware": info.firmware,
        "firmware_version": data.firmware_version,
        "control_board": control_board,
    });

    let identify = IdentifyResult {
        address: ip.to_string(),
        make: info.make,
        model: info.model,
        firmware: info.firmware,
        firmware_family,
        distributor: None,
        version: data.firmware_version.clone(),
        mac: data.mac.map(|m| m.to_string().to_lowercase()),
        serial: data.serial_number.clone(),
        hostname: data.hostname.clone(),
        control_board,
        supports_pools_config: miner.supports_pools_config(),
        auth_status: "authenticated".to_string(),
        evidence_format: "asicrs".to_string(),
        raw_evidence: bounded_json(&evidence),
    };
    let _ = &mut miner;
    Ok((miner, identify, Some(data)))
}

async fn resolve_unmatched_host(
    _config: &AgentConfig,
    ip: Ipv4Addr,
    deadline: Instant,
) -> Result<(Box<dyn Miner>, IdentifyResult, Option<MinerData>), AgentError> {
    let reachable = any_miner_port_open(ip, Duration::from_millis(800), deadline).await?;
    if !reachable {
        return Err(AgentError::MinerUnavailable);
    }

    let ip_addr = IpAddr::V4(ip);
    if let Some((body, headers, status)) = timeout(
        remaining_or_timeout(deadline)?,
        send_web_command_on_port(&ip_addr, "/", 80),
    )
    .await
    .map_err(|_| AgentError::Timeout)?
    {
        let auth_header = headers
            .get("www-authenticate")
            .and_then(|v| v.to_str().ok())
            .unwrap_or("");
        let web_resp = WebResponse {
            body: &body,
            auth_header,
            algo_header: "",
            redirect_header: "",
            status: status.as_u16(),
        };
        if (status.as_u16() == 401 || status.as_u16() == 403)
            && default_firmware_registry()
                .iter()
                .any(|fw| fw.identify_web(&web_resp))
        {
            return Err(AgentError::AuthFailed);
        }
        if VnishFirmware::default().identify_web(&web_resp)
            && let Some((_, _, info_status)) = timeout(
                remaining_or_timeout(deadline)?,
                send_web_command_on_port(&ip_addr, "/api/v1/info", 80),
            )
            .await
            .map_err(|_| AgentError::Timeout)?
            && (info_status.as_u16() == 401 || info_status.as_u16() == 403)
        {
            return Err(AgentError::AuthFailed);
        }
    }

    Err(AgentError::UnknownFirmware)
}

async fn any_miner_port_open(
    ip: Ipv4Addr,
    per_port: Duration,
    deadline: Instant,
) -> Result<bool, AgentError> {
    for port in MINER_PORTS {
        let step = per_port.min(remaining_or_timeout(deadline)?);
        if check_port_open(ip, port, step).await {
            return Ok(true);
        }
    }
    Ok(false)
}

async fn check_port_open(ip: Ipv4Addr, port: u16, limit: Duration) -> bool {
    let addr = SocketAddr::new(IpAddr::V4(ip), port);
    matches!(timeout(limit, TcpStream::connect(addr)).await, Ok(Ok(_)))
}

fn map_telemetry(
    identify: &IdentifyResult,
    data: &MinerData,
    supports_pools_config: bool,
) -> TelemetryResult {
    let hashrate_ths = data
        .hashrate
        .as_ref()
        .map(|h| h.clone().as_unit(HashRateUnit::TeraHash).value)
        .filter(|v| v.is_finite() && *v >= 0.0);

    let expected_hashrate_ths = data
        .expected_hashrate
        .as_ref()
        .map(|h| h.clone().as_unit(HashRateUnit::TeraHash).value)
        .filter(|v| v.is_finite() && *v >= 0.0);

    let power_w = data
        .wattage
        .map(|w| w.as_watts())
        .filter(|v| v.is_finite() && *v >= 0.0);

    let efficiency = data
        .efficiency
        .filter(|v| v.is_finite() && *v >= 0.0);

    let boards = data
        .hashboards
        .iter()
        .take(16)
        .map(|board| {
            let pcb_temp_c = board
                .board_temperature
                .map(|t| t.as_celsius())
                .filter(|v| v.is_finite());
            let inlet_chip_temp_c = board
                .inlet_chip_temperature
                .map(|t| t.as_celsius())
                .filter(|v| v.is_finite());
            let outlet_chip_temp_c = board
                .outlet_chip_temperature
                .map(|t| t.as_celsius())
                .filter(|v| v.is_finite());
            let chip_temp_c = outlet_chip_temp_c.or(inlet_chip_temp_c);
            let temperature_c = chip_temp_c.or(pcb_temp_c);

            BoardTelemetry {
                chain: u16::from(board.position) + 1,
                position: board.position,
                chips: board.working_chips,
                expected_chips: board.expected_chips,
                temperature_c,
                chip_temp_c,
                inlet_chip_temp_c,
                outlet_chip_temp_c,
                pcb_temp_c,
                hashrate_ths: board
                    .hashrate
                    .as_ref()
                    .map(|h| h.clone().as_unit(HashRateUnit::TeraHash).value)
                    .filter(|v| v.is_finite() && *v >= 0.0),
                expected_hashrate_ths: board
                    .expected_hashrate
                    .as_ref()
                    .map(|h| h.clone().as_unit(HashRateUnit::TeraHash).value)
                    .filter(|v| v.is_finite() && *v >= 0.0),
                active: board.active,
                tuned: board.tuned,
                reported_state: board.active.map(|active| {
                    if active { "active" } else { "inactive" }.to_string()
                }),
                reported_fault: None,
                serial: board.serial_number.clone(),
            }
        })
        .collect();

    let fans: Vec<FanTelemetry> = data
        .fans
        .iter()
        .take(16)
        .map(|fan| FanTelemetry {
            id: fan.position,
            rpm: fan
                .rpm
                .map(|r| r.as_rpm())
                .filter(|v| v.is_finite() && *v >= 0.0 && *v <= 1_000_000.0)
                .map(|v| v.round() as u32),
        })
        .collect();

    let fans_rpm: Vec<u32> = fans.iter().filter_map(|f| f.rpm).collect();

    let mut accepted_sum: Option<u64> = None;
    let mut rejected_sum: Option<u64> = None;
    let mut pools = Vec::new();
    for group in &data.pools {
        for pool in &group.pools {
            if let Some(a) = pool.accepted_shares {
                accepted_sum = Some(accepted_sum.unwrap_or(0).saturating_add(a));
            }
            if let Some(r) = pool.rejected_shares {
                rejected_sum = Some(rejected_sum.unwrap_or(0).saturating_add(r));
            }
            if pools.len() < 16 {
                pools.push(PoolStatusTelemetry {
                    position: pool.position,
                    url: pool.url.as_ref().map(ToString::to_string),
                    user: pool.user.clone(),
                    active: pool.active,
                    alive: pool.alive,
                    accepted: pool.accepted_shares,
                    rejected: pool.rejected_shares,
                });
            }
        }
    }

    let all_messages: Vec<MessageTelemetry> = data
        .messages
        .iter()
        .map(|msg| MessageTelemetry {
            timestamp: msg.timestamp,
            code: msg.code,
            severity: msg.severity.to_string(),
            message: msg.message.clone(),
        })
        .collect();
    let (messages, messages_truncated) = bound_messages(all_messages, MAX_TELEMETRY_MESSAGES);

    let operating_state = data.operating_state.as_ref().map(ToString::to_string);
    let reported_state = operating_state
        .as_deref()
        .map(|s| s.to_ascii_lowercase())
        .unwrap_or_else(|| {
            if data.is_mining {
                "mining".to_string()
            } else {
                "stopped".to_string()
            }
        });

    TelemetryResult {
        address: identify.address.clone(),
        make: identify.make.clone(),
        model: identify.model.clone(),
        firmware: identify.firmware.clone(),
        firmware_family: identify.firmware_family.clone(),
        firmware_version: data
            .firmware_version
            .clone()
            .or_else(|| identify.version.clone()),
        firmware_build: None,
        api_version: data.api_version.clone(),
        mac: data
            .mac
            .map(|m| m.to_string().to_lowercase())
            .or_else(|| identify.mac.clone()),
        serial: data
            .serial_number
            .clone()
            .or_else(|| identify.serial.clone()),
        hostname: data
            .hostname
            .clone()
            .or_else(|| identify.hostname.clone()),
        control_board: data
            .control_board_version
            .as_ref()
            .map(|c| c.name.clone())
            .or_else(|| identify.control_board.clone()),
        hashrate_ths,
        expected_hashrate_ths,
        power_w,
        efficiency,
        average_temperature_c: data
            .average_temperature
            .map(|t| t.as_celsius())
            .filter(|v| v.is_finite()),
        fluid_temperature_c: data
            .fluid_temperature
            .map(|t| t.as_celsius())
            .filter(|v| v.is_finite()),
        outlet_fluid_temperature_c: data
            .outlet_fluid_temperature
            .map(|t| t.as_celsius())
            .filter(|v| v.is_finite()),
        uptime_seconds: data.uptime.map(|d| d.as_secs()),
        is_mining: data.is_mining,
        operating_state,
        reported_state,
        accepted: accepted_sum,
        rejected: rejected_sum,
        boards,
        fans,
        fans_rpm,
        pools,
        messages,
        messages_truncated,
        supports_pools_config,
        adapter: ADAPTER_VERSION.to_string(),
        compatibility: "asic-rs read-only telemetry".to_string(),
    }
}

fn non_empty_str(value: Option<&Value>) -> Option<String> {
    value
        .and_then(Value::as_str)
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(ToString::to_string)
}

fn vnish_distributor(raw: &Value) -> Option<String> {
    non_empty_str(raw.get("build_name")).filter(|build| {
        non_empty_str(raw.get("distributor"))
            .is_none_or(|other| build.eq_ignore_ascii_case(&other))
    })
}

fn is_error_severity(severity: &str) -> bool {
    matches!(
        severity.trim().to_ascii_lowercase().as_str(),
        "error" | "errored" | "critical" | "fatal" | "failure" | "failed" | "fault"
    )
}

fn bound_messages(all: Vec<MessageTelemetry>, limit: usize) -> (Vec<MessageTelemetry>, bool) {
    if all.len() <= limit {
        return (all, false);
    }

    let mut errors = Vec::new();
    let mut other = Vec::new();
    for msg in all {
        if is_error_severity(&msg.severity) {
            errors.push(msg);
        } else {
            other.push(msg);
        }
    }

    errors.truncate(limit);
    let remaining = limit.saturating_sub(errors.len());
    errors.extend(other.into_iter().take(remaining));
    (errors, true)
}

fn sanitize_vnish_info(raw: &Value) -> Value {
    let allow: HashSet<&str> = [
        "miner",
        "model",
        "make",
        "fw_name",
        "fw_version",
        "firmware",
        "firmware_family",
        "firmware_version",
        "build_name",
        "distributor",
        "platform",
        "control_board",
        "hr_measure",
        "serial",
        "system",
    ]
    .into_iter()
    .collect();
    let Some(obj) = raw.as_object() else {
        return json!({});
    };
    let mut out = serde_json::Map::new();
    for (k, v) in obj {
        if allow.contains(k.as_str()) {
            out.insert(k.clone(), v.clone());
        }
    }
    Value::Object(out)
}

fn sanitize_bitmain_system_info(raw: &Value) -> Value {
    let allow: HashSet<&str> = [
        "minertype",
        "product_type",
        "system_filesystem_version",
        "system_kernel_version",
        "system_logic_version",
        "macaddr",
        "serial_no",
        "serinum",
        "hostname",
        "fw_name",
        "firmware",
        "firmware_family",
        "build_name",
        "distributor",
        "manufacturer",
        "platform",
    ]
    .into_iter()
    .collect();
    let Some(obj) = raw.as_object() else {
        return json!({});
    };
    let mut out = serde_json::Map::new();
    for (k, v) in obj {
        if allow.contains(k.as_str()) {
            out.insert(k.clone(), v.clone());
        }
    }
    Value::Object(out)
}

fn bounded_json(value: &Value) -> String {
    let encoded = serde_json::to_string(value).unwrap_or_else(|_| "{}".to_string());
    if encoded.len() <= MAX_RAW_EVIDENCE_BYTES {
        encoded
    } else {
        "{}".to_string()
    }
}

fn normalize_firmware_family(firmware: &str) -> String {
    let lower = firmware.trim().to_ascii_lowercase();
    if lower.contains("vnish") {
        "vnish".to_string()
    } else if lower.contains("stock") {
        "stock".to_string()
    } else if lower.contains("braiins") {
        "braiins".to_string()
    } else if lower.contains("lux") {
        "luxos".to_string()
    } else {
        lower
            .chars()
            .map(|c| if c.is_ascii_alphanumeric() { c } else { '_' })
            .collect::<String>()
            .trim_matches('_')
            .to_string()
    }
}

fn normalize_model_key(model: &str) -> String {
    let lower = model.trim().to_ascii_lowercase();
    let stripped = lower.strip_prefix("bitmain ").unwrap_or(&lower);
    let stripped = stripped.strip_prefix("antminer ").unwrap_or(stripped);
    stripped
        .chars()
        .filter(|c| c.is_ascii_alphanumeric())
        .collect()
}

fn is_auth_error(err: &anyhow::Error) -> bool {
    let msg = err.to_string().to_ascii_lowercase();
    is_auth_message(&msg)
}

fn is_auth_message(msg: &str) -> bool {
    let lower = msg.to_ascii_lowercase();
    if lower.contains("unauthorized")
        || lower.contains("forbidden")
        || lower.contains("authentication failed")
        || lower.contains("failed to authenticate")
        || lower.contains("invalid password")
        || lower.contains("wrong password")
        || lower.contains("invalid credentials")
        || lower.contains("access denied")
    {
        return true;
    }

    let has_context = lower.contains("http")
        || lower.contains("status")
        || lower.contains("client error")
        || lower.contains("response")
        || lower.contains("unlock")
        || lower.contains("auth");

    has_context && (has_status_token(&lower, "401") || has_status_token(&lower, "403"))
}

fn has_status_token(haystack: &str, code: &str) -> bool {
    let bytes = haystack.as_bytes();
    for (idx, _) in haystack.match_indices(code) {
        let prev_ok = idx == 0 || {
            let b = bytes[idx - 1];
            !(b.is_ascii_alphanumeric() || b == b'.')
        };
        let end = idx + code.len();
        let next_ok = end == bytes.len() || {
            let b = bytes[end];
            !(b.is_ascii_alphanumeric() || b == b'.')
        };
        if prev_ok && next_ok {
            return true;
        }
    }
    false
}

fn classify_miner_error(err: &anyhow::Error, fallback: AgentError) -> AgentError {
    if is_auth_error(err) {
        AgentError::AuthFailed
    } else {
        fallback
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn discovery_identity_requires_consistent_firmware_and_address_evidence() {
        let ip = Ipv4Addr::new(192, 0, 2, 8);
        let mut stock = json!({
            "minertype": "Antminer S19j Pro",
            "system_filesystem_version": "FR-1.12(251009-S19jPro)",
            "macaddr": "02:00:00:00:ab:cd",
            "hostname": "stock-miner",
            "serinum": "STOCKSERIAL",
        });
        let identity = discovery_identity(ip, "stock", &stock).unwrap();
        assert_eq!(identity.firmware, "Stock");
        assert_eq!(identity.hostname.as_deref(), Some("stock-miner"));
        assert_eq!(identity.serial.as_deref(), Some("STOCKSERIAL"));
        stock["firmware"] = json!("Braiins OS");
        assert!(discovery_identity(ip, "stock", &stock).is_none());
        stock.as_object_mut().unwrap().remove("firmware");
        stock["minertype"] = json!("Antminer S21");
        assert!(discovery_identity(ip, "stock", &stock).is_none());

        let mut vnish = json!({
            "model": "S21",
            "fw_name": "VNish",
            "build_name": "MegaMiner",
            "fw_version": "1.3.6",
            "serial": "VNISHSERIAL",
            "system": {"network_status": {"ip": "192.0.2.8", "mac": "02:00:00:00:ab:cd"}},
        });
        let identity = discovery_identity(ip, "vnish", &vnish).unwrap();
        assert_eq!(identity.firmware, "MegaMiner VNish");
        assert_eq!(identity.version.as_deref(), Some("1.3.6"));
        assert_eq!(identity.serial.as_deref(), Some("VNISHSERIAL"));
        vnish["system"]["network_status"]["ip"] = json!("192.0.2.9");
        assert!(discovery_identity(ip, "vnish", &vnish).is_none());
    }

    #[test]
    fn normalize_firmware_and_model_handles_variants() {
        assert_eq!(normalize_firmware_family("VNish"), "vnish");
        assert_eq!(normalize_firmware_family("AntMiner Stock"), "stock");
        assert_eq!(normalize_firmware_family("Braiins"), "braiins");
        assert_eq!(normalize_firmware_family("LuxOS"), "luxos");
        assert_eq!(normalize_model_key("Antminer S21"), "s21");
        assert_eq!(normalize_model_key("Bitmain S21"), "s21");
        assert_eq!(normalize_model_key("Bitmain Antminer S21"), "s21");
        assert_eq!(normalize_model_key("S19j Pro"), "s19jpro");
    }

    #[test]
    fn assert_expected_identity_rejects_mismatched_target() {
        let actual = IdentifyResult {
            address: "192.0.2.10".to_string(),
            make: "AntMiner".to_string(),
            model: "S21".to_string(),
            firmware: "MegaMiner VNish".to_string(),
            firmware_family: "vnish".to_string(),
            distributor: Some("megaminer".to_string()),
            version: Some("1.3.6".to_string()),
            mac: Some("02:aa:bb:cc:dd:ee".to_string()),
            serial: Some("SER123".to_string()),
            hostname: None,
            control_board: Some("aml".to_string()),
            supports_pools_config: true,
            auth_status: "authenticated".to_string(),
            evidence_format: "vnish-info".to_string(),
            raw_evidence: "{}".to_string(),
        };

        let matching = ExpectedIdentity {
            mac: Some("02:AA:BB:CC:DD:EE".to_string()),
            serial: Some("SER123".to_string()),
            model: Some("Antminer S21".to_string()),
            firmware_family: Some("vnish".to_string()),
        };
        assert!(assert_expected_identity(&actual, &matching).is_ok());

        let swapped_mac = ExpectedIdentity {
            mac: Some("02:aa:bb:cc:dd:ff".to_string()),
            ..matching
        };
        assert!(matches!(
            assert_expected_identity(&actual, &swapped_mac),
            Err(AgentError::IdentityChanged)
        ));

        let empty_expected = ExpectedIdentity::default();
        assert!(matches!(
            assert_expected_identity(&actual, &empty_expected),
            Err(AgentError::InvalidRequest)
        ));

        let serial_only = ExpectedIdentity {
            mac: None,
            serial: Some("SER123".to_string()),
            model: None,
            firmware_family: None,
        };
        assert!(assert_expected_identity(&actual, &serial_only).is_ok());

        let blank_model = ExpectedIdentity {
            mac: Some("02:aa:bb:cc:dd:ee".to_string()),
            serial: None,
            model: Some("   ".to_string()),
            firmware_family: None,
        };
        assert!(matches!(
            assert_expected_identity(&actual, &blank_model),
            Err(AgentError::InvalidRequest)
        ));
    }

    #[test]
    fn is_auth_message_matches_status_tokens_and_avoids_network_false_positives() {
        for expected_auth in [
            "HTTP status client error (401 Unauthorized) for url http://10.0.0.5/unlock",
            "status 403",
            "Unlock response status: 401",
            "Invalid password",
            "Authentication failed",
        ] {
            assert!(is_auth_message(expected_auth), "should match: {expected_auth}");
        }

        for non_auth in [
            "connect 10.0.4.101:80 failed",
            "timeout after 401ms",
            "read 403 bytes",
            "HTTP port 4010 unreachable",
            "response byte 10.401.1",
        ] {
            assert!(!is_auth_message(non_auth), "should not match: {non_auth}");
        }
    }

    #[test]
    fn pool_write_item_debug_redacts_password() {
        let item = PoolWriteItem {
            url: "stratum+tcp://pool.example.invalid:3333".to_string(),
            user: "worker.02aabbccddee".to_string(),
            pass: "super-secret-pool-password".to_string(),
        };
        let rendered = format!("{item:?}");
        assert!(rendered.contains("[redacted]"));
        assert!(!rendered.contains("super-secret-pool-password"));
    }

    #[test]
    fn verify_pool_readback_catches_url_or_user_mismatch() {
        let expected = vec![PoolWriteItem {
            url: "stratum+tcp://pool.example.invalid:3333".to_string(),
            user: "worker.02aabbccddee".to_string(),
            pass: "secret".to_string(),
        }];
        let matching = vec![PoolEntryRead {
            group: "default".to_string(),
            quota: 1,
            position: 0,
            url: "stratum+tcp://pool.example.invalid:3333".to_string(),
            user: "worker.02aabbccddee".to_string(),
            has_password: true,
        }];
        assert!(verify_pool_readback(&expected, &matching).is_ok());

        let mismatched = vec![PoolEntryRead {
            user: "wrong.worker".to_string(),
            ..matching[0].clone()
        }];
        assert!(matches!(
            verify_pool_readback(&expected, &mismatched),
            Err(AgentError::PoolReadbackMismatch)
        ));
    }

    #[test]
    fn map_telemetry_converts_units_and_omits_pool_passwords() {
        use asic_rs::core::data::{
            board::BoardData,
            device::{DeviceInfo, HashAlgorithm},
            fan::FanData,
            hashrate::HashRate,
            operating_state::OperatingState,
            pool::{PoolData, PoolGroupData},
        };
        use asic_rs::core::traits::model::UnknownMinerModel;

        let identify = IdentifyResult {
            address: "192.0.2.10".to_string(),
            make: "AntMiner".to_string(),
            model: "S21".to_string(),
            firmware: "MegaMiner VNish".to_string(),
            firmware_family: "vnish".to_string(),
            distributor: Some("megaminer".to_string()),
            version: Some("1.3.6".to_string()),
            mac: Some("02:00:00:00:00:01".to_string()),
            serial: Some("SN001".to_string()),
            hostname: Some("s21-bench".to_string()),
            control_board: Some("aml".to_string()),
            supports_pools_config: true,
            auth_status: "authenticated".to_string(),
            evidence_format: "vnish-info".to_string(),
            raw_evidence: "{}".to_string(),
        };

        let mut board = BoardData::new(0, Some(108));
        board.working_chips = Some(108);
        board.board_temperature =
            Some(serde_json::from_value(json!({ "degrees_kelvin": 273.15 + 45.0 })).unwrap());
        board.outlet_chip_temperature =
            Some(serde_json::from_value(json!({ "degrees_kelvin": 273.15 + 65.0 })).unwrap());
        board.hashrate = Some(HashRate {
            value: 66_000.0,
            unit: HashRateUnit::GigaHash,
            algo: HashAlgorithm::SHA256,
        });
        board.active = Some(true);

        let data = MinerData {
            schema_version: "1.0.0".to_string(),
            timestamp: 1_700_000_000,
            ip: "192.0.2.10".parse().unwrap(),
            mac: None,
            device_info: DeviceInfo::new(
                UnknownMinerModel {
                    name: "S21".to_string(),
                },
                VnishFirmware::default(),
                HashAlgorithm::SHA256,
            ),
            serial_number: Some("SN001".to_string()),
            hostname: Some("s21-bench".to_string()),
            api_version: Some("1.3.6".to_string()),
            firmware_version: Some("1.3.6".to_string()),
            control_board_version: None,
            expected_hashboards: Some(3),
            hashboards: vec![board],
            hashrate: Some(HashRate {
                value: 200_000.0,
                unit: HashRateUnit::GigaHash,
                algo: HashAlgorithm::SHA256,
            }),
            expected_hashrate: None,
            expected_chips: Some(324),
            total_chips: Some(108),
            expected_fans: Some(4),
            fans: vec![FanData {
                position: 0,
                rpm: Some(
                    serde_json::from_value(json!({
                        "radians_per_second": 4200.0 * std::f64::consts::PI / 30.0
                    }))
                    .unwrap(),
                ),
            }],
            psu_fans: vec![],
            psus: None,
            average_temperature: Some(
                serde_json::from_value(json!({ "degrees_kelvin": 273.15 + 65.0 })).unwrap(),
            ),
            fluid_temperature: None,
            outlet_fluid_temperature: None,
            wattage: Some(serde_json::from_value(json!({ "watts": 3500.0 })).unwrap()),
            tuning_percent: None,
            tuning_target: None,
            scaled_tuning_target: None,
            tuning_capabilities: None,
            efficiency: Some(17.5),
            light_flashing: Some(false),
            messages: vec![],
            uptime: Some(Duration::from_secs(3600)),
            is_mining: true,
            operating_state: Some(OperatingState::Mining {}),
            devfee_connected: Some(false),
            pools: vec![PoolGroupData {
                name: "default".to_string(),
                quota: 1,
                pools: vec![PoolData {
                    position: Some(0),
                    url: Some(PoolURL::from("stratum+tcp://pool.example.invalid:3333".to_string())),
                    accepted_shares: Some(42),
                    rejected_shares: Some(1),
                    last_share_time: None,
                    active: Some(true),
                    alive: Some(true),
                    user: Some("worker.020000000001".to_string()),
                }],
            }],
            best_share: None,
            session_best_share: None,
        };

        let telemetry = map_telemetry(&identify, &data, true);
        assert_eq!(telemetry.hashrate_ths, Some(200.0));
        assert_eq!(telemetry.power_w, Some(3500.0));
        assert!((telemetry.average_temperature_c.unwrap() - 65.0).abs() < 1e-6);
        assert_eq!(telemetry.fans_rpm, vec![4200]);
        assert_eq!(telemetry.fans[0].rpm, Some(4200));
        assert_eq!(telemetry.mac.as_deref(), Some("02:00:00:00:00:01"));
        assert_eq!(telemetry.boards.len(), 1);
        assert_eq!(telemetry.boards[0].chain, 1);
        assert_eq!(telemetry.boards[0].reported_state.as_deref(), Some("active"));
        assert_eq!(telemetry.boards[0].hashrate_ths, Some(66.0));
        assert_eq!(telemetry.accepted, Some(42));
        assert_eq!(telemetry.rejected, Some(1));
        assert_eq!(telemetry.firmware_build, None);
        assert_eq!(telemetry.api_version.as_deref(), Some("1.3.6"));
        assert!(!telemetry.messages_truncated);
        assert_eq!(telemetry.adapter, "asic-rs-0.8.11");
    }

    #[test]
    fn bound_messages_prioritizes_errors_and_reports_truncation() {
        let make_msg = |idx: u32, severity: &str, message: String| MessageTelemetry {
            timestamp: 1_700_000_000 + idx,
            code: u64::from(idx),
            severity: severity.to_string(),
            message,
        };

        let within_limit: Vec<MessageTelemetry> = (0_u32..32)
            .map(|idx| make_msg(idx, "Info", format!("info-{idx}")))
            .collect();
        let (bounded, truncated) = bound_messages(within_limit, MAX_TELEMETRY_MESSAGES);
        assert!(!truncated);
        assert_eq!(bounded.len(), 32);
        assert_eq!(bounded[0].message, "info-0");
        assert_eq!(bounded[31].message, "info-31");

        let mut with_trailing_error: Vec<MessageTelemetry> = (0_u32..32)
            .map(|idx| make_msg(idx, "Info", format!("info-{idx}")))
            .collect();
        with_trailing_error.push(make_msg(
            32,
            "Error",
            "Failed to detect ASIC chips".to_string(),
        ));

        let (bounded, truncated) = bound_messages(with_trailing_error, MAX_TELEMETRY_MESSAGES);
        assert!(truncated);
        assert_eq!(bounded.len(), 32);
        assert_eq!(bounded[0].severity, "Error");
        assert_eq!(bounded[0].message, "Failed to detect ASIC chips");
        assert_eq!(bounded[1].message, "info-0");
        assert_eq!(bounded[31].message, "info-30");

        let all_errors: Vec<MessageTelemetry> = (0_u32..33)
            .map(|idx| make_msg(idx, "Critical", format!("err-{idx}")))
            .collect();
        let (bounded, truncated) = bound_messages(all_errors, MAX_TELEMETRY_MESSAGES);
        assert!(truncated);
        assert_eq!(bounded.len(), 32);
        assert_eq!(bounded[0].message, "err-0");
        assert_eq!(bounded[31].message, "err-31");
    }

    #[test]
    fn write_timeout_preserves_short_remaining_budget_and_rejects_zero() {
        assert!(matches!(write_timeout(Some(0)), Err(AgentError::Timeout)));
        assert_eq!(write_timeout(Some(1)).unwrap(), Duration::from_millis(1));
        assert_eq!(write_timeout(Some(100)).unwrap(), Duration::from_millis(100));
        assert_eq!(
            write_timeout(Some(45_000)).unwrap(),
            Duration::from_millis(MAX_OP_TIMEOUT_MS)
        );
        assert_eq!(write_timeout(None).unwrap(), Duration::from_millis(25_000));
    }

    #[test]
    fn sanitize_identity_evidence_preserves_classifier_conflict_fields() {
        let raw_vnish = json!({
            "miner": "Antminer S21",
            "model": "s21",
            "make": "Bitmain",
            "fw_name": "VNish",
            "fw_version": "1.3.6",
            "firmware": "braiins",
            "firmware_family": "vnish",
            "firmware_version": "1.3.6",
            "build_name": "MegaMiner",
            "distributor": "Other",
            "platform": "aml",
            "control_board": "aml",
            "hr_measure": "GH/s",
            "serial": "SN123",
            "system": {"network_status": {"mac": "02:aa:bb:cc:dd:11"}},
            "password": "secret",
            "token": "tok",
            "pools": [{"url": "stratum+tcp://pool.example.invalid:3333"}]
        });
        let sanitized_vnish = sanitize_vnish_info(&raw_vnish);
        assert_eq!(sanitized_vnish.get("distributor"), Some(&json!("Other")));
        assert_eq!(sanitized_vnish.get("firmware"), Some(&json!("braiins")));
        assert_eq!(sanitized_vnish.get("firmware_family"), Some(&json!("vnish")));
        assert_eq!(sanitized_vnish.get("firmware_version"), Some(&json!("1.3.6")));
        assert_eq!(sanitized_vnish.get("make"), Some(&json!("Bitmain")));
        assert_eq!(sanitized_vnish.get("control_board"), Some(&json!("aml")));
        assert!(sanitized_vnish.get("password").is_none());
        assert!(sanitized_vnish.get("token").is_none());
        assert!(sanitized_vnish.get("pools").is_none());

        assert_eq!(
            vnish_distributor(&json!({"build_name": "MegaMiner"})).as_deref(),
            Some("MegaMiner")
        );
        assert_eq!(
            vnish_distributor(&json!({"build_name": "MegaMiner", "distributor": "megaminer"}))
                .as_deref(),
            Some("MegaMiner")
        );
        assert_eq!(
            vnish_distributor(&json!({"build_name": "MegaMiner", "distributor": "Other"})),
            None
        );

        let raw_stock = json!({
            "minertype": "Antminer S21",
            "system_filesystem_version": "FR-1.12(251009-S21)",
            "fw_name": "stock",
            "firmware": "VNish",
            "firmware_family": "stock",
            "build_name": "MegaMiner",
            "distributor": "Other",
            "password": "secret",
            "token": "tok",
            "pools": []
        });
        let sanitized_stock = sanitize_bitmain_system_info(&raw_stock);
        assert_eq!(sanitized_stock.get("firmware"), Some(&json!("VNish")));
        assert_eq!(sanitized_stock.get("distributor"), Some(&json!("Other")));
        assert_eq!(sanitized_stock.get("fw_name"), Some(&json!("stock")));
        assert_eq!(sanitized_stock.get("build_name"), Some(&json!("MegaMiner")));
        assert!(sanitized_stock.get("password").is_none());
        assert!(sanitized_stock.get("token").is_none());
        assert!(sanitized_stock.get("pools").is_none());
    }
}
