# CashuPayServer

> **A BTCPay-compatible payment gateway that runs on any PHP hosting.**

<!-- jooray-links:start -->
### More from me

**Related projects**

- [cashu-wallet-php](https://github.com/jooray/cashu-wallet-php): a Cashu wallet library in PHP
- [mint-discovery](https://github.com/jooray/mint-discovery): Cashu mint discovery library
- [donation-sink](https://github.com/jooray/donation-sink): accept donations as Cashu tokens
- [btcpay-greenfield-test](https://github.com/jooray/btcpay-greenfield-test): a minimal page for testing BTCPay Greenfield API integrations

**Full project showcase:** [CashuPayServer in my project showcase](https://juraj.bednar.io/showcase/#PAY-01), or [all my projects](https://juraj.bednar.io/showcase/).

I write about building things on [my blog](https://juraj.bednar.io/en/blog-en/). I also wrote a cypherpunk novel, [Tamers of Entropy](https://tamersofentropy.net/), and there is a [trailer](https://tamersofentropy.net/#trailer).
<!-- jooray-links:end -->

Accept Bitcoin Lightning payments without running a full BTCPay Server instance. No Docker, no VPS, no command line. Just upload and go.

**[cashupayserver.org](https://cashupayserver.org/)**

---

## ⚠️ EXPERIMENTAL SOFTWARE - USE AT YOUR OWN RISK ⚠️

**This project is in early development and has NOT been thoroughly tested in production environments.**

- Do NOT use with amounts you cannot afford to lose
- Test with small transactions first
- The software may contain bugs that could result in loss of funds
- No warranty is provided - see the LICENSE file
- Security audits have not been performed

**You are responsible for your own funds. The developers are not liable for any losses.**

**Important:** A selected Cashu mint takes custody of your funds until you withdraw. For maximum sovereignty, run your own mint or enable auto-withdrawal to move funds immediately to your Lightning wallet.

---

## What is CashuPayServer?

CashuPayServer is a PHP-based Bitcoin Lightning payment gateway that implements BTCPay Server's Greenfield API. It uses [Cashu](https://cashu.space/) mints to handle Lightning payments, so you don't need to run your own Lightning node.

```
E-commerce (WooCommerce, etc.)
    │
    ▼ (Greenfield API)
CashuPayServer (PHP)
    │
    ▼ (Cashu Protocol)
Cashu Mint ──► Lightning Network
```

### Key Features

- **Any PHP hosting** - Works on $3/month shared hosting. If it runs WordPress, it runs this.
- **BTCPay-compatible API** - WooCommerce and other BTCPay plugins work by changing one URL.
- **No accounts or KYC** - Your store talks to the mint's public API directly.
- **Pure Lightning experience** - Customers see a normal Lightning invoice.
- **Auto-withdrawal** - Optionally send funds directly to your Lightning address.
- **Open source (MIT)** - Read every line of code. Fork it, audit it yourself.

### Trade-offs

CashuPayServer sits between custodial payment gateways and full self-hosting:

| Solution | Pros | Cons |
|----------|------|------|
| Custodial gateways | Easy setup | KYC, can freeze funds, geographic restrictions |
| BTCPay Server | Full sovereignty | Needs VPS ($20+/mo), Docker, ongoing maintenance |
| **CashuPayServer** | Simple, cheap hosting | Trust mint with funds until withdrawal |

## Requirements

- PHP 8.1 or higher. PHP 8.1 and 8.2, and PHP 8.3+ built against an older libcurl (as on
  Ubuntu 22.04, Debian 11 or RHEL 8/9), are handled: the code restricts outgoing requests to
  HTTPS/HTTP with whichever cURL option the host's PHP has. v0.5.0-alpha to v0.5.4-alpha could
  not reach the mint on such hosts; upgrade if you are on one of them.
- Extensions: `curl`, `json`, `pdo_sqlite`, `bcmath`, `mbstring`
- Recommended: `gmp` (without it the elliptic-curve maths falls back to BCMath and is much slower)
- Apache with mod_rewrite, nginx, or any PHP-capable web server
- A Cashu mint that takes Lightning (bolt11) payments in your store's currency. CashuPayServer
  checks this when you choose the mint, and refuses two kinds:
  - **Test mints.** A mint that announces `demo: true` in its info (NUT-06: a test network or
    a simulated Lightning backend) is not backed by real money, so customers could "pay"
    without paying. CashuPayServer takes no new payments with one, including a mint that
    turns the flag on later: invoices then go to your backup mint, if you have one, and the
    dashboard keeps a notice that the mint is being skipped (until it takes payments again or
    you dismiss it). Money you already hold there stays in your balance and can still be
    withdrawn. For development only, `define('CASHUPAY_ALLOW_DEMO_MINTS', true);` in
    `includes/config.local.php` allows them.
  - **Mints that offer only keysets v3.** The Cashu specification added a newer key type
    (keysets v3: keyset ID version `02`, BLS12-381 keys) that this version does not support
    yet. A mint that offers it *beside* an older keyset works normally; one that offers your
    currency *only* on keysets v3 cannot be used, and a mint that moves there later is
    skipped the same way as a test mint. Money already held at such a mint cannot be
    withdrawn over Lightning; it stays safe in the wallet. To take it out, switch the store
    to another mint and export the old balance as a Cashu token with "Recover Funds From a
    Previous Mint" on the Stores page.

## Installation

### Standalone (Any PHP Hosting)

1. **Download** the latest `cashupayserver.zip` from [GitHub Releases](https://github.com/jooray/cashupayserver/releases)
2. **Create a folder** for it on your web hosting, for example `cashupayserver`, with your host's file manager
3. **Unpack the zip into that folder** (or unpack it on your computer and upload the files into the folder). The zip has no folder of its own: its files go straight into the folder you choose.
4. **Open** the URL in your browser (e.g., `https://yourdomain.com/cashupayserver/`)
5. **Follow** the setup wizard to configure your mint and password

### WordPress Plugin

1. **Download** `cashupay-wordpress.zip` from [GitHub Releases](https://github.com/jooray/cashupayserver/releases)
2. In WordPress admin, go to **Plugins → Add New → Upload Plugin**
3. **Upload** the zip file and activate
4. Go to **Tools → CashuPay** to configure

**If your site runs on nginx** (ask your hosting provider if you are not sure): the plugin
may keep its wallet in `wp-content/cashupay-data/`, inside the website, and nginx does not
read the `.htaccess` file that protects that folder on Apache. Add this rule to the site's
`server { }` block, above the other `location` lines, and reload nginx:

```nginx
location ~* ^/wp-content/cashupay-data/ { deny all; }
```

If WordPress lives in a subfolder (for example `/shop/`), put that in front:
`^/shop/wp-content/cashupay-data/`. CashuPay checks this itself and shows a red warning in
WP Admin, with the exact rule for your site, when the folder can be downloaded. The other
fix is to keep the folder outside the website: move it, then tell the plugin where it is
with a line in `wp-config.php` (above *"That's all, stop editing!"*):

```php
define('CASHUPAY_DATA_DIR', '/home/youruser/cashupay-data');
```
5. Optionally integrates with the BTCPay for WooCommerce plugin if installed (configured during setup), or paste the pairing URL into BTCPay plugin settings manually

### Deployment Options

#### Option 1: Shared Hosting (No Server Configuration)

Upload files to your hosting and use the **front controller URL**:

```
Server URL: https://yoursite.com/cashupayserver/router.php
```

This works on any PHP host without server configuration. The e-commerce plugin will access URLs like:
- `https://yoursite.com/cashupayserver/router.php/api/v1/stores/.../invoices`

On Apache, the API key travels in the `Authorization` header, which Apache keeps from PHP
by default. The included `.htaccess` passes it on, and with PHP as an Apache module
(mod_php) CashuPayServer reads it even without `.htaccess`. With PHP-FPM or CGI behind
Apache and `.htaccess` not honored, every API request is refused as "unauthenticated":
add `CGIPassAuth On` (Apache 2.4.13+) for the CashuPayServer folder in the server
configuration.

#### Option 2: Apache with mod_rewrite

If your host supports `.htaccess` and mod_rewrite (most do), use clean URLs:

```
Server URL: https://yoursite.com/cashupayserver
```

The included `.htaccess` handles URL rewriting automatically.

#### Option 3: nginx

Add to your server block:

```nginx
location /cashupayserver/ {
    # API routing
    location ~ ^/cashupayserver/(api/)?v1/ {
        try_files $uri /cashupayserver/api.php$is_args$args;
    }

    # Pairing with the shop plugin, and the short checkout link it sends customers to
    location = /cashupayserver/api-keys/authorize {
        try_files $uri /cashupayserver/api-keys/authorize.php$is_args$args;
    }
    location ~ ^/cashupayserver/i/([^/]+)/?$ {
        try_files $uri /cashupayserver/payment.php?id=$1;
    }

    # Health check for uptime monitors (health.php works without this, too)
    location = /cashupayserver/health {
        try_files $uri /cashupayserver/health.php$is_args$args;
    }

    # Block sensitive directories (the same list the included .htaccess blocks).
    # data/ holds your wallet: the database, its -wal/-shm files, sessions and the setup code.
    location ~ ^/cashupayserver/(data|includes|cashu-wallet-php|mint-discovery|btcpayserver-api-docs|scripts|docker|docs|tests|wordpress)(/|$) {
        deny all;
    }

    # Second line of defence: the database and its sidecar files, wherever they are
    location ~* \.(sqlite|db)(-wal|-shm|-journal)?$ {
        deny all;
    }

    # Dotfiles (.git, .env, .htaccess, ...)
    location ~ /\. {
        deny all;
    }
}
```

If you installed into a different folder, replace every `/cashupayserver/` above with
your folder's path (or with `/` if CashuPayServer is the whole site).

Then use:
```
Server URL: https://yoursite.com/cashupayserver
```

### Connecting to WooCommerce

After installation, configure WooCommerce to use CashuPayServer:

1. Install the [BTCPay for WooCommerce](https://wordpress.org/plugins/btcpay-greenfield-for-woocommerce/) plugin
2. In WooCommerce → Settings → Payments → BTCPay, set:
   - **BTCPay Server URL**: Your CashuPayServer URL
   - Click **Connect to BTCPay** to start the pairing flow
3. Save and test with a small purchase

## Updating to a New Version

Upgrading never touches your ecash. Your database (`data/`, or `cashupay-data` for the WordPress plugin) is kept completely separate from the application code, and any database changes are applied automatically the first time you load the dashboard after an upgrade — there's no manual migration step to run.

**Before you start**: back up your data folder. It only takes a minute and means you can always roll back if something goes wrong. And remember: your seed phrase (shown in the admin dashboard) is your ultimate backup — it lets you recover your funds even if every file backup fails.

### Standalone (Shared Hosting)

1. **Back up first**: in the dashboard, go to **Settings → Wallet backup** and click **Download database backup**. Keep the file on your own computer.
2. **Download** the new `cashupayserver.zip` from [GitHub Releases](https://github.com/jooray/cashupayserver/releases).
3. **Unpack it directly into your existing installation folder** (the one that contains `admin.php` and the `data` folder) with your host's file manager, or unpack it on your computer and upload the files into that folder, overwriting the old files. The zip has no folder of its own, so do not unpack it into a new subfolder. If you do by mistake, setup in the new copy says so and tells you which folder to delete. Your database is not in the zip, so a normal upload cannot overwrite it. (The zip's `data` folder holds only two small protection files; uploading them is safe.)
   - **Important**: if your FTP program offers a "mirror" or "delete extra files" mode, don't use it here — that could delete your data folder along with everything in it. Do a plain upload/overwrite instead.
5. **Open** your CashuPayServer dashboard in a browser. The database upgrades itself on this first visit — you should land on your normal dashboard, not the setup wizard.

### WordPress Plugin

The plugin keeps its database in a `cashupay-data` folder *outside* the plugin's own directory (the exact path is shown in the CashuPay dashboard under **Settings → Wallet backup**). Updating the plugin only replaces its code, so this data is never touched.

1. **Back up first**: click **Download database backup** in the CashuPay dashboard (**Settings → Wallet backup**).
2. **Download** the new `cashupay-wordpress.zip` from [GitHub Releases](https://github.com/jooray/cashupayserver/releases).
3. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**. WordPress notices the plugin is already installed: click **Replace current with uploaded**.
   - Do **not** delete the plugin to upgrade it. Deleting runs the plugin's clean-up, which also disconnects WooCommerce from CashuPay, and you would have to connect the shop again. Your money and the CashuPay data stay either way.
4. Open **Tools → CashuPay**. The database upgrades itself on this first visit.

### After Upgrading

Open the admin dashboard — it should load normally and show your existing balance and transaction history, with no setup wizard reappearing. If anything looks wrong, restore your backup (see below) and open an issue; your seed phrase always lets you recover funds regardless of what happens to the files.

### Restoring a Backup

On a fresh installation (new hosting, or after the old site was lost), the first setup screen has **Start from a backup file**: upload the `.sqlite` file you downloaded from **Settings → Wallet backup**. Your stores, invoices, shop connection and settings come back. Afterwards, log in with the admin password of the old installation. The wallets then check themselves against the mint for a few minutes before taking payments again, because ecash may have moved since the backup was made.

### Moving the Data Folder

If the dashboard warns that your data folder is inside the website (where it could be downloaded), it offers **Move it to a safe place**. This works even when the wallet already holds money: payments pause for a moment, the data is copied and checked, and the old copy is removed only after the new one works. If your host doesn't let CashuPayServer create the folder, the dashboard gives you a message to send to their support.

### Update Notices and Emergency Shutdown

A few times a day the server fetches `https://cashupayserver.org/version.json` (one plain GET; nothing about your server is sent, though like any web request the site sees your server's address). The dashboard then tells you when a new version exists, and loudly when it is a security release. Nothing is ever downloaded or installed for you.

The same file can carry a **signed emergency notice**, a last resort for a security hole that lets strangers take your money. It must be signed by a key built into CashuPayServer (anything else is ignored) and names the affected versions. An install on one of them shuts itself down completely: every page shows that payments are temporarily unavailable and tells you, the operator, what happened and which version to upload. **Your funds stay where they are** (nothing is sent or deleted; keep your `data` folder), and payments customers made meanwhile are credited after the upgrade. Uploading the fixed version is all it takes to start again; if no fix is out yet, the page says so and the server stays safely off until one is. Turning off the update check in Settings also turns this off. Details: [docs/EMERGENCY-SHUTDOWN.md](docs/EMERGENCY-SHUTDOWN.md).

### Uptime Monitoring

Point an uptime service (UptimeRobot, Uptime Kuma, Better Stack, ...) at the health check. Settings → Uptime monitoring shows the exact address:

| Setup | Address |
|---|---|
| Any standalone install | `https://yoursite.com/cashupayserver/health.php` |
| With `.htaccess` / nginx rules above | `https://yoursite.com/cashupayserver/health` |
| Front controller | `https://yoursite.com/cashupayserver/router.php/health` |
| WordPress plugin | `https://yoursite.com/cashupay/health` |

Without credentials it answers only `{"status":"ok"}`, `{"status":"degraded"}` or `{"status":"unavailable"}`: no version, store, mint or path.

| Status | HTTP | Meaning |
|---|---|---|
| `ok` | 200 | Everything checked is fine. |
| `degraded` | 200 | Payments still work, something needs a look: background tasks have not run for 15 minutes (normal on a quiet shop that relies on visitor traffic), a maintenance task or a single payment check failed, the disk is getting full, or no store is set up yet. |
| `unavailable` | 503 | Payments do not work or soon will not: the database cannot be opened, setup is not finished, the data folder is not writable, the disk is full, checking for customer payments has failed 3 times in a row for over 10 minutes, or the server is under an emergency shutdown (then the body is the shutdown notice, not this JSON). |

**Details** (each check, the background heartbeat from `cron_last_run`/`cron_task_health`, the failing tasks and the number of open invoices, plus the version) are returned to the logged-in operator and to anyone presenting a key: the monitoring key from Settings → Uptime monitoring → "Create private link", or the cron key. Send it as an `X-Health-Key` header; `?key=` works too, for monitors that only take a URL (the key then ends up in web server logs, so prefer the header where you can). A wrong key gets `403`, so a typo in the monitor shows up instead of looking healthy. Replacing or removing the private link in Settings retires the old key at once. The monitoring key can only read the health check.

The check is read-only: a few indexed database reads, no network requests, no background run started, nothing written. It accepts `GET` and `HEAD` (`405` otherwise) and is sent with `Cache-Control: no-store`. It is not rate-limited by CashuPayServer, because the request limiter itself writes to the database; it costs less than loading the checkout page, and you can limit it at the web server if you need to.

### Fiat Amounts in the Dashboard

The dashboard's **Request** button takes an amount in the store's own unit or in a fiat currency (EUR, USD, CZK and about 30 others). For fiat it shows what the customer will pay in the store's unit, the exchange rate and how old it is, and your conversion fee, before you continue. The server prices the request itself, with the same rules as invoices from your shop (two price sources must agree; if none answers, a rate up to an hour old is used and marked as such; older than that, fiat requests pause). If the rate moved more than 2% between the preview and the click, you are shown the new amount and asked again.

**Settings → Exchange Rate Settings → "Also show the balance in"** picks a currency for an approximate value under the balance of a store that holds sats, and the currency the Request button starts with. It is a dashboard setting only: the Greenfield API, invoice amounts and currencies, webhooks and the checkout page are not affected by it.

## Security

### Database Protection

The `data/` directory contains your SQLite database with ecash tokens (real Bitcoin value). It **must** be protected from HTTP access.

**Apache**: The `.htaccess` file handles this automatically, if enabled and honored. Verify.

**nginx**: nginx ignores `.htaccess`, so you must add a rule. Use the full block from
[Option 3: nginx](#option-3-nginx) above. The essential lines, for an install in
`/cashupayserver/` (use your own folder's path; a rule for `/data/` alone does not match
`/cashupayserver/data/`):

```nginx
location ~ ^/cashupayserver/data(/|$) { deny all; }
location ~* \.(sqlite|db)(-wal|-shm|-journal)?$ { deny all; }
```

For the WordPress plugin the folder is usually `wp-content/cashupay-data/`:
`location ~* ^/wp-content/cashupay-data/ { deny all; }`.

**Verify protection** (the `-wal` file holds the most recent payments and needs the same protection):
```bash
curl -I https://yoursite.com/cashupayserver/data/cashupay.sqlite
curl -I https://yoursite.com/cashupayserver/data/cashupay.sqlite-wal
# Both should return 403 Forbidden or 404 Not Found, NOT the file!
```

**Best practice**: Store data outside web root by creating `includes/config.local.php`:
```php
<?php
define('CASHUPAY_DATA_DIR', '/home/user/cashupay-data');
```

### Seed Phrase

Your seed phrase is your backup. Write it down and store it safely. If you lose access to your server, you can recover your funds with the seed phrase.

**Warning**: Do not import the seed phrase into another wallet you use actively. Using the same seed in multiple wallets causes coin loss.

### Known Limitation: CPU Cost of the Public Receive Endpoint

`receive.php` accepts ecash tokens from anyone, so it is a public endpoint. It accepts request bodies up to about 272 KiB, the size of the largest token the wallet library reads. A crafted JSON body of that size can cost roughly 0.3–2 seconds of CPU to parse, compared with a few milliseconds for a normal payment. The endpoint allows 20 requests per minute per client address, which limits a single source. Several sources together (or one IPv6 client rotating addresses) could keep a small shared-hosting PHP pool busy and slow down checkout while the requests continue. Funds and data are not affected.

If you run on a host where this matters, limit request bodies for `receive.php` at the web server (for example nginx `client_max_body_size 128k;` in a `location` for it) or add a per-address request limit there.

## Development

### Quick Start with PHP Built-in Server

The simplest way to run CashuPayServer locally:

```bash
git clone --recurse-submodules https://github.com/jooray/cashupayserver.git
cd cashupayserver
php -S localhost:8000 router.php
```

Open http://localhost:8000 in your browser.

The `router.php` handles routing and **blocks access to sensitive directories** even without Apache/nginx configuration.

### Docker Test Environment

Two Docker configurations are available for **testing only** (not production). Both include WordPress, WooCommerce, and the BTCPay plugin pre-installed with SQLite (no MySQL needed).

See [DOCKER.md](DOCKER.md) for detailed setup instructions, persistent data volumes, and troubleshooting.

#### Standalone + WordPress (for testing both)

```bash
git clone --recurse-submodules https://github.com/jooray/cashupayserver.git
cd cashupayserver

docker build -f docker/Dockerfile.standalone -t cashupayserver-standalone .
docker run -p 127.0.0.1:80:80 -p 127.0.0.1:8080:8080 cashupayserver-standalone
```

This starts:
- **WordPress + WooCommerce**: http://localhost (login: admin/admin)
- **CashuPayServer standalone**: http://localhost:8080

#### WordPress Plugin Only

```bash
docker build -f docker/Dockerfile.wordpress -t cashupayserver-wordpress .
docker run -p 127.0.0.1:80:80 cashupayserver-wordpress
```

This starts:
- **WordPress with CashuPay plugin pre-installed**: http://localhost (login: admin/admin)
- Plugin available at **Tools → CashuPay**

### Building Distribution Packages

```bash
# Build standalone zip
./scripts/build-standalone.sh
# Output: build/cashupayserver.zip

# Build WordPress plugin
./scripts/build-wordpress-plugin.sh
# Output: build/cashupay-wordpress.zip
```

### Building mint-discovery Bundle

If you modify the mint-discovery submodule:

```bash
cd mint-discovery
npm install
npm run build
cp dist/mint-discovery.bundle.js ../assets/js/
```

## Security for Development Environments

**When running directly from the git repository (not from the distribution zip), you MUST ensure your web server blocks access to sensitive files.**

The distribution zip only includes necessary files. The git repository contains test scripts, examples, and documentation that should never be web-accessible.

### What Needs Protection

| Directory/File | Contains | Risk if Exposed |
|---------------|----------|-----------------|
| `data/` | SQLite database with ecash tokens | **Critical** - Loss of funds |
| `includes/` | PHP classes | Code execution |
| `cashu-wallet-php/` | Library with test scripts | Code execution |
| `mint-discovery/` | Node.js source | Info leak |
| `scripts/` | Build scripts | Info leak |
| `docker/` | Docker configs | Info leak |
| `docs/`, `btcpayserver-api-docs/` | Documentation | Info leak |
| `tests/` | Test scripts (command-line only) | Info leak |
| `wordpress/` | Plugin source (unused in standalone) | Info leak |

### Apache (Development)

The `.htaccess` file handles this if:
- `mod_rewrite` is enabled
- `AllowOverride All` is set

Verify it's working:
```bash
curl -I http://localhost/data/
# Should return 403 Forbidden

curl -I http://localhost/cashu-wallet-php/test-wallet.php
# Should return 403 Forbidden
```

### nginx (Development)

nginx ignores `.htaccess`. Add this to your server block:

```nginx
# Block sensitive directories (the same list the included .htaccess blocks)
location ~ ^/(data|includes|cashu-wallet-php|mint-discovery|btcpayserver-api-docs|scripts|docker|docs|tests|wordpress)(/|$) {
    deny all;
}

# Block dotfiles (.git, .env, .claude, ...)
location ~ /\. {
    deny all;
}

# Block database files, including the -wal/-shm sidecars SQLite writes next to them
location ~* \.(sqlite|db)(-wal|-shm|-journal)?$ {
    deny all;
}
```

### PHP Built-in Server

Using `router.php` is safe - it blocks sensitive paths:

```bash
php -S localhost:8000 router.php
```

**Do NOT use** `php -S localhost:8000` without the router - it will serve all files!

## API Reference

CashuPayServer implements the BTCPay Server Greenfield API:

### Create Invoice
```bash
curl -X POST "https://yoursite.com/api/v1/stores/{storeId}/invoices" \
  -H "Authorization: token YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"amount": "10.00", "currency": "EUR"}'
```

### Get Invoice
```bash
curl "https://yoursite.com/api/v1/stores/{storeId}/invoices/{invoiceId}" \
  -H "Authorization: token YOUR_API_KEY"
```

### Webhooks

Register webhooks to receive payment notifications:

```bash
curl -X POST "https://yoursite.com/api/v1/stores/{storeId}/webhooks" \
  -H "Authorization: token YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "url": "https://yourshop.com/webhook",
    "authorizedEvents": {"everything": true}
  }'
```

Webhook events: `InvoiceCreated`, `InvoiceReceivedPayment`, `InvoiceSettled`, `InvoiceExpired`, `InvoiceInvalid`

## Troubleshooting

### "404 Not Found" on API calls

Your server may not support URL rewriting. Use the front controller URL:
```
https://yoursite.com/cashupayserver/router.php
```

### "Forbidden" when accessing setup

Check that the web server can read PHP executables.

### Payments not detected

1. Check that your mint is online
2. Click the refresh button in your dashboard
3. Enable PHP error logging to see detailed errors

## Related Projects

- **[cashu-wallet-php](https://github.com/jooray/cashu-wallet-php)** - Standalone PHP library for Cashu protocol
- **[btcpay-greenfield-test](https://github.com/jooray/btcpay-greenfield-test)** - Minimalistic PHP page to test BTCPay Server's Greenfield API integrations
- **[BTCPay Server](https://btcpayserver.org/)** - The gold standard for self-hosted Bitcoin payments
- **[Cashu](https://cashu.space/)** - Ecash protocol for Bitcoin

## Contributing

Contributions are welcome! Please:

1. Fork the repository
2. Create a feature branch
3. Make your changes
4. Test thoroughly
5. Submit a pull request

## Support and Value4Value

If you like this project, I would appreciate if you contributed time, talent, or treasure.

**Time and talent** can be used in testing it out, fixing bugs, or submitting pull requests.

**Treasure** can be [donated here](https://cashupayserver.org/#donate). You can also enable optional donations when withdrawing funds - a small percentage goes back to support development.

## License

MIT License - see [LICENSE](LICENSE) file.

## Links

- **Website**: [cashupayserver.org](https://cashupayserver.org/)
- **Issues**: [GitHub Issues](https://github.com/jooray/cashupayserver/issues)
