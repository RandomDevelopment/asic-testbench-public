use std::net::{IpAddr, Ipv4Addr};

use ipnet::{IpNet, Ipv4Net};

use crate::miner::AgentError;

pub const MAX_DISCOVERY_ADDRESSES: usize = 1024;

const FORBIDDEN_CIDRS: &[&str] = &[
    "0.0.0.0/8",
    "127.0.0.0/8",
    "169.254.0.0/16",
    "100.64.0.0/10",
    "168.63.129.16/32",
    "224.0.0.0/4",
    "240.0.0.0/4",
];

#[derive(Clone, Debug)]
pub struct AdmissionPolicy {
    allowed: Vec<Ipv4Net>,
    denied: Vec<Ipv4Net>,
    forbidden: Vec<Ipv4Net>,
}

impl AdmissionPolicy {
    pub fn new(allowed: &[String], denied: &[String]) -> Result<Self, AgentError> {
        Self::build(allowed, denied, false)
    }

    #[cfg(test)]
    pub fn new_for_test(allowed: &[String], denied: &[String]) -> Result<Self, AgentError> {
        Self::build(allowed, denied, true)
    }

    fn build(
        allowed: &[String],
        denied: &[String],
        allow_loopback_for_test: bool,
    ) -> Result<Self, AgentError> {
        if allowed.is_empty() || denied.is_empty() {
            return Err(AgentError::DestinationDenied);
        }

        let allowed = parse_ipv4_networks(allowed)?;
        let denied = parse_denied_networks(denied)?;
        let forbidden = FORBIDDEN_CIDRS
            .iter()
            .filter(|cidr| !(allow_loopback_for_test && **cidr == "127.0.0.0/8"))
            .map(|cidr| cidr.parse::<Ipv4Net>())
            .collect::<Result<Vec<_>, _>>()
            .map_err(|_| AgentError::DestinationDenied)?;

        Ok(Self {
            allowed,
            denied,
            forbidden,
        })
    }

    pub fn admit_single(&self, raw_address: &str) -> Result<Ipv4Addr, AgentError> {
        let addr = raw_address
            .trim()
            .parse::<Ipv4Addr>()
            .map_err(|_| AgentError::InvalidAddress)?;
        if !self.is_admitted(addr) {
            return Err(AgentError::DestinationDenied);
        }
        Ok(addr)
    }

    pub fn is_admitted(&self, addr: Ipv4Addr) -> bool {
        self.allowed.iter().any(|net| net.contains(&addr))
            && !self.denied.iter().any(|net| net.contains(&addr))
            && !self.forbidden.iter().any(|net| net.contains(&addr))
    }

    /// Expand a discovery scope (`ip`, `cidr`, or `start-end`), requiring every
    /// host in the requested scope to sit within `allowed`, and omitting hosts
    /// excluded by `denied` or `forbidden`.
    pub fn admit_scope(
        &self,
        raw_scope: &str,
        max_addresses: usize,
    ) -> Result<Vec<Ipv4Addr>, AgentError> {
        let (start, end) = parse_scope(raw_scope, max_addresses)?;
        let mut targets = Vec::new();
        for raw in start..=end {
            let addr = Ipv4Addr::from(raw);
            if !self.allowed.iter().any(|net| net.contains(&addr)) {
                return Err(AgentError::DestinationDenied);
            }
            if !self.denied.iter().any(|net| net.contains(&addr))
                && !self.forbidden.iter().any(|net| net.contains(&addr))
            {
                targets.push(addr);
            }
        }
        if targets.is_empty() {
            return Err(AgentError::DestinationDenied);
        }
        Ok(targets)
    }
}

fn parse_ipv4_networks(raw: &[String]) -> Result<Vec<Ipv4Net>, AgentError> {
    if raw.len() > 64 {
        return Err(AgentError::DestinationDenied);
    }
    let mut result = Vec::with_capacity(raw.len());
    for entry in raw {
        let trimmed = entry.trim();
        let net = if trimmed.contains('/') {
            let parsed: Ipv4Net = trimmed.parse().map_err(|_| AgentError::DestinationDenied)?;
            if parsed.prefix_len() == 0 || parsed.network() != parsed.addr() {
                return Err(AgentError::DestinationDenied);
            }
            parsed
        } else {
            let addr: Ipv4Addr = trimmed.parse().map_err(|_| AgentError::DestinationDenied)?;
            Ipv4Net::new(addr, 32).map_err(|_| AgentError::DestinationDenied)?
        };
        result.push(net);
    }
    Ok(result)
}

fn parse_denied_networks(raw: &[String]) -> Result<Vec<Ipv4Net>, AgentError> {
    if raw.is_empty() || raw.len() > 64 {
        return Err(AgentError::DestinationDenied);
    }
    let mut result = Vec::with_capacity(raw.len());
    for entry in raw {
        let trimmed = entry.trim();
        if trimmed.contains('/') {
            let parsed: IpNet = trimmed.parse().map_err(|_| AgentError::DestinationDenied)?;
            if parsed.prefix_len() == 0 || parsed.network() != parsed.addr() {
                return Err(AgentError::DestinationDenied);
            }
            if let IpNet::V4(v4) = parsed {
                result.push(v4);
            }
        } else {
            let addr: IpAddr = trimmed.parse().map_err(|_| AgentError::DestinationDenied)?;
            if let IpAddr::V4(v4) = addr {
                result.push(Ipv4Net::new(v4, 32).map_err(|_| AgentError::DestinationDenied)?);
            }
        }
    }
    Ok(result)
}

fn parse_scope(raw: &str, max_addresses: usize) -> Result<(u32, u32), AgentError> {
    let trimmed = raw.trim();
    if trimmed.is_empty() || trimmed.len() > 64 {
        return Err(AgentError::InvalidScope);
    }

    let (start, end) = if let Some((first_raw, last_raw)) = trimmed.split_once('-') {
        if last_raw.contains('-') {
            return Err(AgentError::InvalidScope);
        }
        let first_str = first_raw.trim();
        let mut last_str = last_raw.trim().to_string();
        if !last_str.is_empty()
            && last_str.len() <= 3
            && last_str.bytes().all(|b| b.is_ascii_digit())
            && let Some(dot) = first_str.rfind('.')
        {
            last_str = format!("{}{}", &first_str[..=dot], last_str);
        }
        let start = u32::from(
            first_str
                .parse::<Ipv4Addr>()
                .map_err(|_| AgentError::InvalidScope)?,
        );
        let end = u32::from(
            last_str
                .parse::<Ipv4Addr>()
                .map_err(|_| AgentError::InvalidScope)?,
        );
        if end < start {
            return Err(AgentError::InvalidScope);
        }
        (start, end)
    } else if let Some((addr_str, prefix_str)) = trimmed.split_once('/') {
        let prefix: u8 = prefix_str.parse().map_err(|_| AgentError::InvalidScope)?;
        if prefix > 32 || addr_str.contains('/') {
            return Err(AgentError::InvalidScope);
        }
        let addr = addr_str
            .trim()
            .parse::<Ipv4Addr>()
            .map_err(|_| AgentError::InvalidScope)?;
        let net = Ipv4Net::new(addr, prefix)
            .map_err(|_| AgentError::InvalidScope)?
            .trunc();
        (u32::from(net.network()), u32::from(net.broadcast()))
    } else {
        let addr = u32::from(
            trimmed
                .parse::<Ipv4Addr>()
                .map_err(|_| AgentError::InvalidScope)?,
        );
        (addr, addr)
    };

    let count = u64::from(end) - u64::from(start) + 1;
    if count > max_addresses as u64 {
        return Err(AgentError::RangeTooLarge);
    }
    Ok((start, end))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn admission_enforces_allowed_denied_and_forbidden_networks() {
        let policy = AdmissionPolicy::new(
            &["10.0.0.0/22".to_string()],
            &["10.0.0.1/32".to_string(), "10.0.3.193/32".to_string()],
        )
        .unwrap();

        assert!(policy.admit_single("10.0.3.103").is_ok());
        assert!(matches!(
            policy.admit_single("10.0.0.1"),
            Err(AgentError::DestinationDenied)
        ));
        assert!(matches!(
            policy.admit_single("10.0.3.193"),
            Err(AgentError::DestinationDenied)
        ));
        assert!(matches!(
            policy.admit_single("192.168.1.10"),
            Err(AgentError::DestinationDenied)
        ));
        assert!(matches!(
            policy.admit_single("127.0.0.1"),
            Err(AgentError::DestinationDenied)
        ));
        assert!(matches!(
            policy.admit_single("169.254.169.254"),
            Err(AgentError::DestinationDenied)
        ));
    }

    #[test]
    fn scope_rejects_partial_overlap_and_filters_denied_addresses() {
        let policy = AdmissionPolicy::new(
            &["10.0.0.0/22".to_string()],
            &["10.0.0.1/32".to_string(), "10.0.3.193/32".to_string()],
        )
        .unwrap();

        let targets = policy.admit_scope("10.0.0.0/22", MAX_DISCOVERY_ADDRESSES).unwrap();
        assert_eq!(targets.len(), 1022);
        assert!(!targets.contains(&Ipv4Addr::new(10, 0, 0, 1)));
        assert!(!targets.contains(&Ipv4Addr::new(10, 0, 3, 193)));

        let short_range = policy.admit_scope("10.0.0.1-5", MAX_DISCOVERY_ADDRESSES).unwrap();
        assert_eq!(short_range.len(), 4);
        assert!(!short_range.contains(&Ipv4Addr::new(10, 0, 0, 1)));

        assert!(matches!(
            policy.admit_scope("10.0.0.0/21", MAX_DISCOVERY_ADDRESSES),
            Err(AgentError::RangeTooLarge)
        ));
        assert!(matches!(
            policy.admit_scope("10.0.4.0/24", MAX_DISCOVERY_ADDRESSES),
            Err(AgentError::DestinationDenied)
        ));
        assert!(matches!(
            policy.admit_scope("10.0.0.1/32", MAX_DISCOVERY_ADDRESSES),
            Err(AgentError::DestinationDenied)
        ));
    }

    #[test]
    fn empty_policy_always_denies() {
        assert!(matches!(
            AdmissionPolicy::new(&[], &["127.0.0.0/8".to_string()]),
            Err(AgentError::DestinationDenied)
        ));
        assert!(matches!(
            AdmissionPolicy::new(&["10.0.0.0/24".to_string()], &[]),
            Err(AgentError::DestinationDenied)
        ));
    }

    #[test]
    fn denied_networks_accepts_valid_ipv6_and_rejects_malformed_ipv6() {
        let policy = AdmissionPolicy::new(
            &["10.0.0.0/24".to_string()],
            &[
                "10.0.0.1/32".to_string(),
                "fc00::/7".to_string(),
                "::1".to_string(),
            ],
        )
        .unwrap();

        assert!(policy.admit_single("10.0.0.2").is_ok());
        assert!(matches!(
            policy.admit_single("10.0.0.1"),
            Err(AgentError::DestinationDenied)
        ));

        for bad in ["fc00::1/7", "::/0"] {
            assert!(matches!(
                AdmissionPolicy::new(&["10.0.0.0/24".to_string()], &[bad.to_string()]),
                Err(AgentError::DestinationDenied)
            ));
        }
    }
}
