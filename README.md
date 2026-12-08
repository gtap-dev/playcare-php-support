# playcare/support

Lets Playcare look after a PHP site that is not WordPress. Installed on the site, it answers
Playcare's signed requests with the site's PHP version, its framework and every package Composer
installed, so Playcare can show outdated and vulnerable packages. It changes nothing on the site.

MIT licensed ([LICENSE](LICENSE)); what changed in each version is in [CHANGELOG.md](CHANGELOG.md).
This repository is a read-only copy, updated on every release: the package is developed, and its
issues and changes are handled, in Playcare's main repository. Pull requests and issues here are not
read; ask your Playcare contact at gotoAndPlay instead.

## Install on a site

Needs PHP 8.1 or newer with the `sodium` extension (bundled with PHP since 7.2).

1. Add the package:

   ```sh
   composer require playcare/support
   ```

   Versions follow [Semantic Versioning](https://semver.org/). While the package is 0.x, the
   `^0.1` Composer writes takes only patch releases (0.1.1, 0.1.2): `composer update
   playcare/support` stays on 0.1. A new minor version (0.2.0) may need a change on the site (see
   the changelog) and is taken with `composer require playcare/support:^0.2`.

2. Commit an entry file into the site's public web root, `playcare.php` by default (copy
   [`playcare.php`](playcare.php) and fix the path to `vendor/autoload.php`):

   ```php
   <?php
   require __DIR__ . '/../vendor/autoload.php';
   Playcare\Support\Endpoint::run();
   ```

   Commit it, do not create it on the server: a deploy that syncs with `--delete` would remove it.
   If the entry file is not at `/playcare.php`, tell Playcare its path on the domain.

   **Only the entry file may be reachable over the web.** `vendor/` and `var/` must be outside the
   web root (as above, one folder up), or denied by the web server. If `vendor/composer/installed.json`
   can be downloaded, anyone can read the package list the signed endpoint guards, and the signature
   protects nothing.

3. Set `PLAYCARE_SITE_KEY` in the site's environment to the value Playcare shows once under
   "Connect PHP site". If the site reads its environment from a `.env` file that only its own
   front controller loads, the entry file does not see it: pass the value in with the package's
   `EnvFile::siteKey()`, which reads `PLAYCARE_SITE_KEY` and nothing else from the file. It never
   throws and never prints (a missing, unreadable or odd file gives `null`, and the request gets the
   plain 403), unlike a full dotenv loader that would run for every anonymous request and could print
   a path and a line of the file when it is malformed. The environment, when it has the value, wins.
   For a Yii 2 site whose `.env` is two folders above the web root:

   ```php
   <?php
   require __DIR__ . '/../../vendor/autoload.php';
   Playcare\Support\Endpoint::run([
       'site_key' => getenv('PLAYCARE_SITE_KEY') ?: Playcare\Support\EnvFile::siteKey(__DIR__ . '/../../../.env'),
   ]);
   ```

   `EnvFile` understands `PLAYCARE_SITE_KEY=value`, optionally after `export `, bare (up to a ` #`
   comment) or in single or double quotes; the last such line counts.

4. Let Playcare in. A site behind HTTP basic auth or an IP allowlist must let Playcare's requests
   reach the entry file: ask Playcare for the address to allow (or give Playcare the basic-auth login).

5. In Playcare, run "Check connection" on the domain.

`Endpoint::run()` takes optional settings:

| Option | Default | What |
|---|---|---|
| `site_key` | `PLAYCARE_SITE_KEY` from the environment | The site key, when it is not in the environment |
| `nonce_dir` | `<project>/var/playcare-nonces`, beside `vendor/` | Where used request nonces are kept for 10 minutes (see below) |
| `site_url` | The entry file's folder, e.g. `https://example.com` | The site's URL, when that folder is not it |

### The nonce directory

Every request Playcare sends carries a nonce the package keeps for 10 minutes, so a captured request
cannot be sent again. By default they go to `var/playcare-nonces` in the folder that holds Composer's
`vendor/` (the site's project), not the system temp directory: on shared hosting that is often shared
between accounts, and another account that can create or write the folder first could block the
endpoint or delete nonces to replay a request. The package creates the folder `0700` (and any missing
parent, such as `var/`, the same), with a deny-all `.htaccess` and an empty `index.html` in it in case it
ends up under the web root. The folder is refused when:

- it is a symlink (it could point anywhere, and the old nonces would be gone);
- it does not belong to the user PHP runs as, or its group or others may write to it;
- its parent folder belongs to another user (root is fine) or its group or others may write to it,
  unless that parent is sticky as `/tmp` is: whoever may write the parent can put another folder in
  its place. A group-writable `var/` (some frameworks set `0775`) needs `chmod g-w`, or `nonce_dir`
  set to a folder that passes.

The mode checks are skipped on Windows, where PHP cannot tell. A deploy that deletes the folder
(`rsync --delete`) is fine: it is made again on the next request. Nonces are kept as `n_<nonce>` files,
and only those are ever deleted; bare 32-character files an older version of the package left there
can be deleted by hand. On a host where several sites run PHP as the same user, each of them can reach
the others' nonce folders: these checks cannot tell such sites apart.

Add the folder to the site's `.gitignore`, so used nonces are never committed:

```gitignore
/var/playcare-nonces/
```

Set `nonce_dir` when the project folder is not writable by PHP (a runtime folder the framework
already writes, such as Yii's `runtime/`). When the folder cannot be used, a signed request gets
500 `{"success": false, "code": "nonce_store_unwritable"}` and Playcare shows what to fix; an unsigned
caller still gets the plain 403.

## The site key

`PLAYCARE_SITE_KEY` is one copyable value:

```
pcsk1.<domain uuid>.<key id>.<Ed25519 public key, base64url without padding>
```

for example
`pcsk1.6f1c2a4e-9b1d-4c1e-8a2b-3d4e5f607182.a1b2c3d4e5f60718.DMmTqS6zuU4ibgf97mm98kP_GOCBX8HchPIYPRilwYg`.
The uuid is lower-case, the key id lower-case hex. Nothing in it is secret: it lets the site check
that a request came from Playcare, never lets anyone sign one. A value that does not parse makes
the site refuse every request.

## What Playcare sends

The same signed request Playcare sends its WordPress plugin:

- `POST <entry URL>` with a form body `gotoandplay_support_action=info` (plus the fields Playcare
  sends every site, such as `backups_to_keep`, which the package ignores), on a Cloudflare domain too:
  a GET's URL is the same on every request, so a cache in front of the site could keep the answer.
  Redirects are not followed. The package still answers a signed GET with the action in the query
  (an older Playcare sent one to Cloudflare domains).
- Headers `X-Playcare-Key-Id`, `X-Playcare-Timestamp`, `X-Playcare-Nonce` (32 hex) and
  `X-Playcare-Signature`: base64 Ed25519 signature over
  `METHOD \n lower-case host \n path?query \n sha256(body) \n timestamp \n nonce \n domain uuid`.

The package accepts a request when the key id is the site key's, the timestamp is within 300
seconds, the body is at most 64 KB, the signature verifies over the site's own domain uuid, and the
nonce has not been used in the last 600 seconds. The headers, key id and timestamp are checked before
the body is read; a `Content-Length` over 64 KB is refused unread. Anything else, including a site
with no site key or a PHP without the `sodium` extension, gets `403
{"success": false, "error": "Unauthorized"}` and nothing more.

Every answer carries `Cache-Control: private, no-store`, `CDN-Cache-Control: no-store` and
`Vary: X-Playcare-Signature`, so no browser, proxy or CDN keeps it. Anything printed while the package
runs (a notice, a framework's error handler) is dropped, so the status and these headers always go out
and the JSON answer is all the body holds; output before `run()` (a byte-order mark in the entry file)
cannot be taken back.

## Answers

`info` (200):

```json
{
  "success": true,
  "php_version": "8.1.34",
  "framework": {"name": "Yii 2", "package": "yiisoft/yii2", "version": "2.0.55"},
  "site_url": "https://example.com",
  "packages": [
    {"name": "yiisoft/yii2", "version": "2.0.55", "source_url": "https://github.com/yiisoft/yii2-framework.git",
     "reference": "b900eecdb225041a4c4e0f5e0e5336f606a23bdb", "time": "2026-05-09T14:50:57+00:00",
     "constraint": "~2.0.6"}
  ]
}
```

- `framework`: the first of `laravel/framework`, `yiisoft/yii2`, `slim/slim`, `symfony/http-kernel`
  that is installed, else `null`.
- `packages`: every package in `vendor/composer/installed.json` (Composer 1 and 2 formats), sorted
  by name. `version` is Composer's (`2.0.55`, `v6.4.5`, `dev-master`); `source_url` and `reference`
  are the source's, or the dist's when there is no source. `source_url` keeps only the scheme, host,
  port and path: a user and token (`https://user:token@…`), a query (`?key=…`) and a fragment are
  dropped, scp-style `git@host:org/repo.git` is sent as `ssh://host/org/repo.git`, a local path
  (a path repository) as it is, and anything the package cannot take apart as `null`. `time` is Composer's release time of
  that version or commit. `vendor/` is found from Composer's own autoloader, never configured.
  `constraint` is what the project's `composer.json` requires the package by, from `require` or
  `require-dev` (`^5.9`); `null` for a package only another package requires, or when that file cannot be
  read (a `composer.json` not deployed). The file is the one in the project root Composer itself names
  (`Composer\InstalledVersions::getRootPackage()['install_path']`, Composer 2.1+), so a custom `vendor-dir`
  finds it; with an older Composer, the one beside `vendor/`. Nothing outside that root is read.
- When `installed.json` cannot be read: 500 `{"success": false, "code": "packages_unreadable"}`,
  never an empty list.
- When the nonce directory cannot be used (after the signature verified): 500
  `{"success": false, "code": "nonce_store_unwritable"}`.

Any other action (400), so Playcare knows the package is out of date (it never checks the
package's version):

```json
{"success": false, "code": "unknown_action", "error": "Unknown action \"…\" — the Playcare package on this site is out of date"}
```
