# Local WHMCS for the CookiePal module

WHMCS 9.1 on PHP 8.3 + Apache + ionCube Loader 15, MariaDB 11.4 (strict mode off), and Mailpit to catch email.
Everything listens on `127.0.0.1` only. A development-licence install must not be public, and the module only
calls out to `*.cookiepal.io`, so WHMCS needs no public URL.

Checked with WHMCS 9.1.2 on Apple silicon: the image builds with PHP 8.3 and ionCube Loader 15, with every
extension WHMCS 9.1 lists (gd, imap, intl, bcmath, gmp, soap, zip, pdo_mysql, curl, openssl, mbstring).

| URL | What |
|---|---|
| http://localhost:8080/ | WHMCS client area |
| http://localhost:8080/admin/ | WHMCS admin area |
| http://localhost:8025/ | Mailpit (every email WHMCS sends) |

## 1. Prerequisites

- Docker Desktop running.
- **A WHMCS licence.** WHMCS is commercial software: you need a licence key, for example a development licence
  from WHMCS. Keep it out of this folder and out of your shell history (use the `.env` file, step 4).
- **A WHMCS Marketplace account.** The Getting Started Wizard in WHMCS 9.1 won't let a fresh install skip its
  MarketConnect step, so a Marketplace account has to be connected before the admin area opens.
- The WHMCS 9.1 zip from the WHMCS Members Area > Downloads.
- This repository's working tree: the compose file mounts `../../modules/servers/cookiepal` into WHMCS, so
  edits take effect on the next request. To mount another checkout, set `COOKIEPAL_MODULE_DIR` in `.env`
  (copy `.env.example`).

## 2. Unzip WHMCS

```sh
cd qa/local-whmcs
mkdir -p whmcs
unzip -q ~/Downloads/whmcs_v91*.zip -d /tmp/whmcs-zip
# The zip holds one top-level folder, "whmcs/" (plus README.txt and EULA.txt). Copy its contents, not the folder itself.
cp -R /tmp/whmcs-zip/whmcs/. whmcs/
rm -rf /tmp/whmcs-zip
```

`whmcs/` is ignored by git: WHMCS's files are proprietary and never belong in this repository. Don't create
`whmcs/modules/servers/cookiepal`: the compose file mounts the module there.

9.1.2 ships `configuration.sample.php` (not `configuration.php.new`). Don't create `configuration.php` if you use
the command-line installer: it refuses to run when the file exists. The browser installer needs it, so for that
path run `cp whmcs/configuration.sample.php whmcs/configuration.php` first.

## 3. Start

```sh
docker compose up -d --build        # add --profile cron to also run WHMCS's cron every 5 minutes
```

Docker Desktop must stay open: when it quits, the containers stop and localhost:8080 stops answering.

## 4. Run the installer

### Command line (the key is never typed or shown)

Put `WHMCS_LICENSE_KEY`, `WHMCS_ADMIN_USER`, `WHMCS_ADMIN_PASSWORD` and `WHMCS_CC_ENCRYPTION_HASH` in `.env`
(see `.env.example`; `.env` is ignored by git). The encryption hash is any long random string, for example
`openssl rand -hex 32`. Then pipe them as JSON into the installer:

```sh
set -a; . ./.env; set +a
python3 -c 'import json,os; print(json.dumps({"admin":{"username":os.environ["WHMCS_ADMIN_USER"],"password":os.environ["WHMCS_ADMIN_PASSWORD"]},"configuration":{"license":os.environ["WHMCS_LICENSE_KEY"],"db_host":"db","db_port":"3306","db_username":"whmcs","db_password":os.environ.get("WHMCS_DB_PASSWORD","whmcs-local-only"),"db_name":"whmcs","cc_encryption_hash":os.environ["WHMCS_CC_ENCRYPTION_HASH"],"mysql_charset":"utf8"}}))' \
| docker compose exec -T -u www-data whmcs php -f /var/www/html/install/bin/installer.php -- -i -n -c >/dev/null
docker compose exec whmcs rm -rf /var/www/html/install
chmod 600 whmcs/configuration.php    # it holds the licence key and the DB password
```

Send the output to `/dev/null` (or delete it afterwards): the installer prints the admin password at the end.
Then open http://localhost:8080/admin/ and sign in. **The first sign-in shows the WHMCS End User License
Agreement, which the licence holder accepts.** After that, carry on at step 7 below.

What to expect after the install:

- **Invalid licence on first visit.** The first browser visit may show "Invalid License". Reissue the key in the
  WHMCS Members Area (Services > My Licenses > the key > Reissue), then open the admin area at `localhost`.
- **MarketConnect step is required.** The Getting Started Wizard won't let a fresh install skip it. Connect a
  WHMCS Marketplace account.
- **Password asked again.** WHMCS asks for the admin password again before it opens Products/Services.
- **Product group first.** The first product needs a product group to exist.
- **Payment gateway for orders.** Add New Order, and the `AddOrder` API the end-to-end harness uses, need an
  active payment gateway. Activate the offline **Mail In Payment** gateway (Apps & Integrations > Payments):
  nothing is sent anywhere, and with free products and `noinvoice` no invoices are made.
- **Email fails until step 7.** Sending fails with `/usr/sbin/sendmail: not found` until mail is set to SMTP
  `mail:1025`. After that every email WHMCS sends lands in Mailpit at http://localhost:8025/.
- **OPcache warning.** WHMCS warns that OPcache is enabled and recommends turning it off. The Dockerfile enables
  it; remove `opcache` from the `docker-php-ext-install` line and rebuild to follow that advice.

### Browser

1. Open http://localhost:8080/install/install.php.
2. Accept the EULA and pass the requirements check.
3. Enter your licence key.
4. Fill in the database step:
   - host `db`, port `3306`
   - database `whmcs`, user `whmcs`
   - password `whmcs-local-only`, unless you set `WHMCS_DB_PASSWORD` in `.env`
5. Create the admin user. Keep its password in a password manager, not in this folder.
6. Remove the installer: `docker compose exec whmcs rm -rf /var/www/html/install`
7. In **Configuration > System Settings > General Settings**:
   - Set the System URL to `http://localhost:8080/`.
   - Under Mail, choose SMTP, host `mail`, port `1025`, no SSL and no authentication.

### The licence and this host

The licence locks to the domain (`localhost`), IP and directory on its first check. Each host you install on,
and each time your public IP changes, the admin area can say "License Invalid". Reissue the key in the WHMCS
Members Area: Services > My Licenses > the key > **Reissue**. Then reload the admin area. A development licence
allows this; check your licence terms for how often.

## 5. Check the CookiePal module is listed

1. Go to **Configuration > System Settings > Servers > Add New Server**. `CookiePal` should appear in the Module
   list.
2. Create the server record. The module only accepts `*.cookiepal.io` hostnames over HTTPS with certificate
   checks, so it can't point at a local mock.
   - Hostname: `dev-agency-api.cookiepal.io` (CookiePal's staging agency API; the end-to-end harness refuses
     any other host)
   - Password: a staging agency API key, issued by CookiePal
   - Then click **Test Connection**.
3. Go to **Configuration > System Settings > Products/Services**. Create a product of type "Other" and choose the
   CookiePal module on its Module Settings tab. (The harness creates its own hidden products, so this step is only
   for testing by hand.)

If the module isn't listed, check that the mount is populated:

```sh
docker compose exec whmcs ls /var/www/html/modules/servers/cookiepal
```

It should show `cookiepal.php`. Then read **Utilities > Logs > Module Log** (turn on logging there first) and
`docker compose logs whmcs`.

## Everyday use

```sh
docker compose logs -f whmcs   # PHP errors go to stderr
docker compose down            # stop; the database is kept in the "db" volume
docker compose down -v         # stop and wipe the database (you'll need to run the installer again)
```

Edits in the module's working tree take effect on the next request; nothing needs rebuilding.
