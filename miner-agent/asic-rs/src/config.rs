use std::collections::HashMap;
use std::fmt;
use std::fs::{File, OpenOptions};
use std::io::Read;
use std::os::fd::AsRawFd;
use std::os::unix::fs::OpenOptionsExt;
use std::path::Path;

use serde::Deserialize;

use crate::admission::AdmissionPolicy;
use crate::miner::AgentError;

const DEFAULT_CONFIG_PATH: &str = "/run/testbench-bench/config.json";
const MAX_CONFIG_BYTES: usize = 16 * 1024;

#[derive(Clone)]
pub struct Credential {
    pub username: String,
    pub password: Option<String>,
    pub token: Option<String>,
}

impl fmt::Debug for Credential {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Credential")
            .field("username", &self.username)
            .field("password", &self.password.as_ref().map(|_| "[redacted]"))
            .field("token", &self.token.as_ref().map(|_| "[redacted]"))
            .finish()
    }
}

#[derive(Clone, Debug)]
pub struct AgentConfig {
    pub admission: AdmissionPolicy,
    pub vnish_password: String,
    pub stock_username: String,
    pub stock_password: String,
    pub firmware_auth: HashMap<String, Credential>,
}

#[derive(Deserialize)]
struct StoredConfig {
    password: Option<String>,
    stock_username: Option<String>,
    stock_password: Option<String>,
    bench_network: Option<BenchNetworkField>,
    bench_networks: Option<BenchNetworkField>,
    denied_networks: Option<Vec<String>>,
    firmware_auth: Option<HashMap<String, StoredCredential>>,
}

#[derive(Deserialize)]
#[serde(untagged)]
enum BenchNetworkField {
    Single(String),
    List(Vec<String>),
}

#[derive(Deserialize)]
struct StoredCredential {
    username: Option<String>,
    password: Option<String>,
    token: Option<String>,
}

struct FlockGuard(File);

impl Drop for FlockGuard {
    fn drop(&mut self) {
        // Unlock while File handle is still open; File closes after Drop finishes.
        unsafe {
            libc::flock(self.0.as_raw_fd(), libc::LOCK_UN);
        }
    }
}

impl AgentConfig {
    pub fn load_from_env() -> Result<Self, AgentError> {
        let path_override = std::env::var("TESTBENCH_BENCH_CONFIG")
            .ok()
            .filter(|v| !v.trim().is_empty());
        let path = path_override.as_deref().unwrap_or(DEFAULT_CONFIG_PATH);
        let stored = read_stored_config(Path::new(path));
        Self::from_sources(
            stored.as_ref(),
            env_nonempty("VNISH_BENCH_NETWORK"),
            env_nonempty("VNISH_BENCH_DENIED_NETWORKS"),
            env_nonempty("VNISH_BENCH_PASSWORD"),
            env_nonempty("BITMAIN_BENCH_USERNAME"),
            env_nonempty("BITMAIN_BENCH_PASSWORD"),
            env_nonempty("ASIC_RS_AUTH_JSON"),
            false,
        )
    }

    #[allow(clippy::too_many_arguments)]
    fn from_sources(
        stored: Option<&StoredConfig>,
        env_networks: Option<String>,
        env_denied: Option<String>,
        env_vnish_pw: Option<String>,
        env_stock_user: Option<String>,
        env_stock_pw: Option<String>,
        env_auth_json: Option<String>,
        allow_loopback_for_test: bool,
    ) -> Result<Self, AgentError> {
        let networks = match env_networks {
            Some(raw) => split_csv(&raw),
            None => match stored.and_then(|s| s.bench_networks.as_ref().or(s.bench_network.as_ref())) {
                Some(BenchNetworkField::Single(raw)) => split_csv(raw),
                Some(BenchNetworkField::List(items)) => clean_list(items),
                None => Vec::new(),
            },
        };
        let denied = match env_denied {
            Some(raw) => split_csv(&raw),
            None => stored
                .and_then(|s| s.denied_networks.as_ref())
                .map(|items| clean_list(items))
                .unwrap_or_default(),
        };

        let admission = if allow_loopback_for_test {
            #[cfg(test)]
            {
                AdmissionPolicy::new_for_test(&networks, &denied)?
            }
            #[cfg(not(test))]
            {
                AdmissionPolicy::new(&networks, &denied)?
            }
        } else {
            AdmissionPolicy::new(&networks, &denied)?
        };

        let vnish_password = env_vnish_pw
            .or_else(|| stored.and_then(|s| non_empty(s.password.as_deref())))
            .unwrap_or_default();

        let stock_username = env_stock_user
            .or_else(|| stored.and_then(|s| non_empty(s.stock_username.as_deref())))
            .unwrap_or_else(|| "root".to_string());

        let stock_password = env_stock_pw
            .or_else(|| stored.and_then(|s| non_empty(s.stock_password.as_deref())))
            .unwrap_or_else(|| "root".to_string());

        let mut firmware_auth = HashMap::new();
        if let Some(map) = stored.and_then(|s| s.firmware_auth.as_ref()) {
            insert_auth_entries(&mut firmware_auth, map);
        }
        if let Some(raw_json) = env_auth_json {
            match serde_json::from_str::<HashMap<String, StoredCredential>>(&raw_json) {
                Ok(parsed) => insert_auth_entries(&mut firmware_auth, &parsed),
                Err(_) => eprintln!(
                    "{}",
                    serde_json::json!({
                        "at": crate::server::utc_now(),
                        "asic_rs_action": "config_warning",
                        "error": "invalid_asic_rs_auth_json",
                    })
                ),
            }
        }

        Ok(Self {
            admission,
            vnish_password,
            stock_username,
            stock_password,
            firmware_auth,
        })
    }

    #[cfg(test)]
    pub fn for_test(
        networks: Vec<String>,
        denied: Vec<String>,
        vnish_password: &str,
        stock_username: &str,
        stock_password: &str,
    ) -> Result<Self, AgentError> {
        Self::from_sources(
            None,
            Some(networks.join(",")),
            Some(denied.join(",")),
            (!vnish_password.is_empty()).then(|| vnish_password.to_string()),
            Some(stock_username.to_string()),
            Some(stock_password.to_string()),
            None,
            true,
        )
    }

    #[cfg(test)]
    pub fn from_config_path_for_test(path: &Path) -> Result<Self, AgentError> {
        let stored = read_stored_config(path);
        Self::from_sources(stored.as_ref(), None, None, None, None, None, None, false)
    }
}

fn insert_auth_entries(
    dest: &mut HashMap<String, Credential>,
    source: &HashMap<String, StoredCredential>,
) {
    for (firmware, entry) in source {
        let name = firmware.trim();
        if name.is_empty() {
            continue;
        }
        if let Some(token) = non_empty(entry.token.as_deref()) {
            dest.insert(
                name.to_string(),
                Credential {
                    username: String::new(),
                    password: None,
                    token: Some(token),
                },
            );
        } else if let Some(password) = non_empty(entry.password.as_deref()) {
            dest.insert(
                name.to_string(),
                Credential {
                    username: entry.username.clone().unwrap_or_default(),
                    password: Some(password),
                    token: None,
                },
            );
        }
    }
}

fn read_stored_config(path: &Path) -> Option<StoredConfig> {
    let meta = std::fs::symlink_metadata(path).ok()?;
    if !meta.file_type().is_file() || meta.len() > MAX_CONFIG_BYTES as u64 {
        return None;
    }

    let file = OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_NOFOLLOW)
        .open(path)
        .ok()?;
    if unsafe { libc::flock(file.as_raw_fd(), libc::LOCK_SH) } != 0 {
        return None;
    }
    let guard = FlockGuard(file);

    let handle_meta = guard.0.metadata().ok()?;
    if !handle_meta.file_type().is_file() || handle_meta.len() > MAX_CONFIG_BYTES as u64 {
        return None;
    }

    let mut raw = Vec::with_capacity((handle_meta.len() as usize).min(MAX_CONFIG_BYTES) + 1);
    (&guard.0)
        .take((MAX_CONFIG_BYTES + 1) as u64)
        .read_to_end(&mut raw)
        .ok()?;
    if raw.len() > MAX_CONFIG_BYTES {
        return None;
    }

    serde_json::from_slice::<StoredConfig>(&raw).ok()
}

fn env_nonempty(name: &str) -> Option<String> {
    std::env::var(name).ok().filter(|v| !v.trim().is_empty())
}

fn non_empty(value: Option<&str>) -> Option<String> {
    value.filter(|v| !v.is_empty()).map(ToString::to_string)
}

fn split_csv(raw: &str) -> Vec<String> {
    raw.split(',')
        .map(str::trim)
        .filter(|item| !item.is_empty())
        .map(ToString::to_string)
        .collect()
}

fn clean_list(items: &[String]) -> Vec<String> {
    items
        .iter()
        .map(|item| item.trim())
        .filter(|item| !item.is_empty())
        .map(ToString::to_string)
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::os::unix::fs::symlink;

    #[test]
    fn config_rejects_symlinks_and_oversized_files() {
        let dir = std::env::temp_dir().join(format!("asic-rs-cfg-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();

        let target = dir.join("real.json");
        std::fs::write(
            &target,
            r#"{"bench_network":"192.0.2.0/24","denied_networks":["192.0.2.1/32"],"password":"pw"}"#,
        )
        .unwrap();
        let link = dir.join("link.json");
        symlink(&target, &link).unwrap();

        assert!(AgentConfig::from_config_path_for_test(&link).is_err());

        let big = dir.join("big.json");
        std::fs::write(&big, vec![b' '; MAX_CONFIG_BYTES + 1]).unwrap();
        assert!(AgentConfig::from_config_path_for_test(&big).is_err());

        let loaded = AgentConfig::from_config_path_for_test(&target).unwrap();
        assert_eq!(loaded.vnish_password, "pw");
        assert_eq!(loaded.stock_username, "root");
        assert_eq!(loaded.stock_password, "root");

        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn credential_debug_redacts_secrets() {
        let cred = Credential {
            username: "admin".to_string(),
            password: Some("super-secret-pw".to_string()),
            token: Some("super-secret-tok".to_string()),
        };
        let rendered = format!("{cred:?}");
        assert!(rendered.contains("admin"));
        assert!(!rendered.contains("super-secret-pw"));
        assert!(!rendered.contains("super-secret-tok"));
    }

    #[test]
    fn shared_flock_read_and_malformed_auth_json_behave_safely() {
        let dir = std::env::temp_dir().join(format!("asic-rs-flock-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();

        let cfg_path = dir.join("config.json");
        std::fs::write(
            &cfg_path,
            r#"{"bench_network":"192.0.2.0/24","denied_networks":["192.0.2.1/32"],"password":"pw","firmware_auth":{"Braiins":{"username":"root","password":"b-pw"}}}"#,
        )
        .unwrap();

        let peer = OpenOptions::new().read(true).open(&cfg_path).unwrap();
        assert_eq!(unsafe { libc::flock(peer.as_raw_fd(), libc::LOCK_SH) }, 0);
        let stored = read_stored_config(&cfg_path);
        assert!(stored.is_some());
        drop(peer);

        let parsed = AgentConfig::from_sources(
            stored.as_ref(),
            None,
            None,
            None,
            None,
            None,
            Some("{invalid-json".to_string()),
            false,
        )
        .unwrap();
        assert_eq!(parsed.vnish_password, "pw");
        assert_eq!(
            parsed
                .firmware_auth
                .get("Braiins")
                .and_then(|c| c.password.as_deref()),
            Some("b-pw")
        );

        let _ = std::fs::remove_dir_all(&dir);
    }
}
