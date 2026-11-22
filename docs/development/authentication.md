# Local accounts

Migrate the database, then run `docker compose exec web php artisan app:bootstrap-admin EMAIL --name="NAME"` through authorized local console access. The command prompts twice for a password of at least 16 characters and no more than 72 bytes. It never accepts a default password. It serializes bootstrap with an expiring database lock and refuses once any account exists. There is no public registration or bootstrap route.

Recovery uses `docker compose exec web php artisan app:recover-account EMAIL --actor=ADMIN_EMAIL`. It prompts twice, changes the password hash, removes remember credentials, revokes the user's database sessions, and appends an account event with separate target and administrator actor identifiers. Historical events without an identified actor remain null. Access to this console is privileged account-recovery authority. Neither command prints passwords or stores them in account events.

If the recovery confirmation differs, the command reports `Passwords do not match.` and exits unsuccessfully. The existing password and sessions remain valid, and no recovery event is recorded.

Login requires CSRF, regenerates the session, and limits failed attempts to five per normalized email/IP pair per minute. Logout requires POST and CSRF and invalidates the session. Cookies use Secure when `APP_URL` uses HTTPS and remain usable for the documented local HTTP mode. Set `SESSION_SECURE_COOKIE=true` when an HTTPS ingress fronts a deployment. Set `TRUSTED_PROXIES` to the explicit ingress IP addresses or CIDRs, separated by commas. The default trusts no proxy. Wildcards, REMOTE_ADDR, and catch-all CIDRs are rejected. Only forwarded client IP and scheme are trusted; forwarded host headers are ignored. The ingress must replace client-supplied forwarding headers and every trusted hop must be listed before enabling this setting. Cookies remain HttpOnly and SameSite Lax. Database sessions expire after 120 idle minutes. The health endpoint remains stateless and public.

Administrators may configure the application. Authenticated operators may amend facts, approve workflows, and correct reports when those future actions exist. Every such future command must persist its actor and evidence in that issue's domain audit transaction. Account events record bootstrap, login, logout, and console recovery. The administrator-bootstrap action with a null actor denotes the authorized console caller before any account exists. Login and logout record the authenticated account; console recovery records the verified administrator. Hardware safety mutations are explicitly denied until exact-target authorization and safeguards exist. No hardware controls or speculative approval endpoints are included.

Feature tests cover protected/denied routes, password hashing, serialization redaction, administrator bootstrap, roles, throttling, session expiry, and recovery. Browser tests exercise real login/logout cookies and CSRF rejection without default credentials outside the disposable test fixture.

Bootstrap prompts for the administrator name when `--name` is omitted, before collecting a password. Throttled and invalid logins return the same credential error and use Laravel's default 200-millisecond failed-login delay so limiter buckets do not reveal whether an account exists. Existing accounts still share a limit across MariaDB-equivalent email spellings.

Login holds the account row until credential validation and any automatic password rehash finish. Console recovery therefore cannot commit between validation and rehash. The login session records Laravel's HMAC of the authenticated password hash, so delayed session writes cannot revive credentials revoked by recovery and do not expose the raw password verifier in session storage.

Unknown-account login performs one discarded hash with the configured hasher inside Laravel's 200-millisecond timebox. It uses the same configured hash cost as ordinary password verification, without a fixed dummy verifier. Recovery explicitly writes a null remember token before saving. The cookie URL fallback compares the HTTPS scheme without case sensitivity.

The login path rejects NUL bytes before account lookup and counts at most 30 login attempts per source IP per minute before hashing, in addition to the per-account bucket. This keeps malformed input consistent and bounds dummy-hash work when clients vary email addresses.

The per-account counter reserves each attempt atomically before password work. Requests beyond five use the same credential error and delay. A successful login clears its account bucket; failed logins keep the reserved attempt.

Account-throttled responses perform discarded hashing with the configured password cost and the same minimum timebox as unknown accounts. The source limit runs before account lookup and bounds this work to 30 requests per minute. Account throttling still prevents credential verification after the fifth admission.
