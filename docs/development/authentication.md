# Local accounts

Migrate the database, then run `docker compose exec web php artisan app:bootstrap-admin EMAIL --name="NAME"` through authorized local console access. The command prompts twice for a password of at least 16 characters and never accepts a default password. It serializes bootstrap with an expiring database lock and refuses once any account exists. There is no public registration or bootstrap route.

Recovery uses `docker compose exec web php artisan app:recover-account EMAIL --actor=ADMIN_EMAIL`. It prompts twice, changes the password hash, removes remember credentials, revokes the user's database sessions, and appends an attributed account event. Access to this console is privileged account-recovery authority. Neither command prints passwords or stores them in account events.

Login requires CSRF, regenerates the session, and limits failed attempts to five per normalized email/IP pair per minute. Logout requires POST and CSRF and invalidates the session. Cookies use Secure when `APP_URL` uses HTTPS and remain usable for the documented local HTTP mode. Set `SESSION_SECURE_COOKIE=true` when an HTTPS ingress fronts a deployment. Cookies remain HttpOnly and SameSite Lax. Database sessions expire after 120 idle minutes. The health endpoint remains stateless and public.

Administrators may configure the application. Authenticated operators may amend facts, approve workflows, and correct reports when those future actions exist. Every such future command must persist its actor and evidence in that issue's domain audit transaction. Account events currently attribute bootstrap, login, logout, and console recovery. Hardware safety mutations are explicitly denied until exact-target authorization and safeguards exist. No hardware controls or speculative approval endpoints are included.

Feature tests cover protected/denied routes, password hashing, serialization redaction, administrator bootstrap, roles, throttling, session expiry, and recovery. Browser tests exercise real login/logout cookies and CSRF rejection without default credentials outside the disposable test fixture.
