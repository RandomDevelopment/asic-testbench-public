use std::fs::File;
use std::io::Read;
use std::net::SocketAddr;
use std::process::Stdio;

use asic_rs_agent::server::{ServerState, bind_loopback, serve};
use tokio::process::Command;
use tokio::signal::unix::{SignalKind, signal};

#[tokio::main]
async fn main() -> anyhow::Result<()> {
    let args: Vec<String> = std::env::args().collect();
    if args.get(1).map(String::as_str) != Some("serve") {
        anyhow::bail!("usage: asic-rs-agent serve --listen 127.0.0.1:8083 [--supervise-php]");
    }

    let mut listen = "127.0.0.1:8083".to_string();
    let mut supervise_php = false;
    let mut idx = 2;
    while idx < args.len() {
        match args[idx].as_str() {
            "--listen" => {
                let value = args
                    .get(idx + 1)
                    .ok_or_else(|| anyhow::anyhow!("missing --listen value"))?;
                listen = value.clone();
                idx += 2;
            }
            "--supervise-php" => {
                supervise_php = true;
                idx += 1;
            }
            other => anyhow::bail!("unexpected argument: {other}"),
        }
    }

    let addr: SocketAddr = listen.parse()?;
    let listener = bind_loopback(addr).await?;
    let bound_addr = listener.local_addr()?;
    let internal_token = std::env::var("ASIC_RS_INTERNAL_TOKEN")
        .ok()
        .filter(|t| t.len() >= 32)
        .unwrap_or_else(generate_hex_token);

    let state = ServerState::new(internal_token.clone(), true, None);

    if !supervise_php {
        return serve(listener, state).await;
    }

    let server_task = tokio::spawn(async move { serve(listener, state).await });
    let mut child = Command::new("php")
        .args([
            "-d",
            "display_errors=0",
            "-d",
            "log_errors=0",
            "-S",
            "0.0.0.0:8082",
            "miner-agent/observation.php",
        ])
        .env("ASIC_RS_URL", format!("http://{bound_addr}"))
        .env("ASIC_RS_INTERNAL_TOKEN", &internal_token)
        .stdin(Stdio::null())
        .kill_on_drop(true)
        .spawn()?;

    let mut sigterm = signal(SignalKind::terminate())?;
    let mut sigint = signal(SignalKind::interrupt())?;

    tokio::select! {
        status = child.wait() => {
            let code = status.map(|s| s.code().unwrap_or(1)).unwrap_or(1);
            anyhow::bail!("observation PHP server exited with status {code}");
        }
        server_res = server_task => {
            let _ = child.kill().await;
            let _ = child.wait().await;
            match server_res {
                Ok(inner) => inner?,
                Err(join_err) => return Err(join_err.into()),
            }
            Ok(())
        }
        _ = sigterm.recv() => {
            terminate_child(&mut child).await;
            Ok(())
        }
        _ = sigint.recv() => {
            terminate_child(&mut child).await;
            Ok(())
        }
    }
}

async fn terminate_child(child: &mut tokio::process::Child) {
    if let Some(pid) = child.id() {
        unsafe {
            libc::kill(pid as libc::pid_t, libc::SIGTERM);
        }
    }
    let _ = tokio::time::timeout(std::time::Duration::from_secs(3), child.wait()).await;
    let _ = child.kill().await;
    let _ = child.wait().await;
}

fn generate_hex_token() -> String {
    let mut bytes = [0_u8; 32];
    if let Ok(mut file) = File::open("/dev/urandom")
        && file.read_exact(&mut bytes).is_ok()
    {
        return bytes.iter().map(|b| format!("{b:02x}")).collect();
    }
    panic!("cannot read /dev/urandom for internal agent token");
}
