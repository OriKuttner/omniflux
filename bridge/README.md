# OmniFlux Bridge (`omnifluxbridge.php`)

A single-file, zero-friction bridge that lets you run any OmniFlux web application inside a standard Apache + PHP environment (both `VirtualHost` and `.htaccess` shared hosting).

---

## Why Use OmniFlux Bridge?

Unlike traditional PHP scripts that start and stop on every HTTP request, an OmniFlux web application is a **long-running server process** (so its HTTP routes, background timers like `every` / `wait`, and in-memory state stay alive).

Normally, running a long-lived Node.js / OmniFlux app behind Apache requires setting up a separate background process manager, configuring reverse-proxy rules, manually assigning ports, and restarting the process after every code update.

**`omnifluxbridge.php` handles all of that automatically in one file:**
- **No background daemon setup:** You do not need to install or manage external process managers or root-only Apache modules.
- **No manual port management:** The bridge automatically assigns a free local port (`127.0.0.1`) for each app, so multiple OmniFlux apps can run on the same server without port conflicts.
- **Single-process guarantee:** Even if many visitors arrive at the same time, only one instance of your OmniFlux app runs—keeping your timers and local JSON database (`db.json`) safe from duplicate execution.
- **Works everywhere:** Runs in a VPS `VirtualHost` or in shared hosting with just a `.htaccess` file.

---

## How It Works

1. **Static files** (CSS, client-side JS, images) in `public/` are served directly by Apache for maximum speed.
2. **Dynamic requests** (routes handled by your OmniFlux app) are routed by Apache to `omnifluxbridge.php` via `FallbackResource /omnifluxbridge.php`.
3. **Automatic startup (on first request):** If your OmniFlux app is not running yet, `omnifluxbridge.php`:
   - Acquires an exclusive file lock (`flock`) so only one process starts.
   - Launches your compiled OmniFlux `.js` file (using a tiny `node -r` hook to bind a free port on `127.0.0.1`) or standalone executable binary in the background.
   - Saves the assigned port, process ID (PID), and file timestamp in `/tmp/omniflux_<dir>_<app>_<hash>.*`.
4. **Request forwarding:** Every incoming HTTP request (method, headers, cookies, JSON body, and file uploads) is forwarded to `http://127.0.0.1:<port>`, and the response from OmniFlux is returned to the browser.
5. **Automatic restart on deploy:** Whenever you overwrite your app file or update `restart.txt` in the app's working directory, the next HTTP request cleanly stops the old process and starts the updated version.

---

## Requirements

- Apache 2.4+ with PHP (`mod_php` or `php-fpm`)
- PHP `curl` extension enabled (`php-curl`)
- Node.js installed on the server (when running `.js` bundles)

---

## Installation

### Option A: Global Installation (Recommended for VPS / Multiple Sites)

Install `omnifluxbridge.php` once in `/usr/local/share/omniflux/` so every `VirtualHost` on your server can share it:

```bash
sudo mkdir -p /usr/local/share/omniflux
sudo cp bridge/omnifluxbridge.php /usr/local/share/omniflux/omnifluxbridge.php
sudo chmod 644 /usr/local/share/omniflux/omnifluxbridge.php
```

Optionally, create a global Apache config snippet (e.g. `/etc/apache2/conf-available/omnifluxbridge.conf`):

```apache
Alias /omnifluxbridge.php /usr/local/share/omniflux/omnifluxbridge.php

<Directory /usr/local/share/omniflux>
    Require all granted
</Directory>
```

Enable it and reload Apache:

```bash
sudo a2enconf omnifluxbridge
sudo systemctl reload apache2
```

Now every `VirtualHost` can simply use `FallbackResource /omnifluxbridge.php` without copying the PHP file into each project's `public/` folder.

---

### Option B: Per-Project Installation (Shared Hosting / No Root)

Copy `bridge/omnifluxbridge.php` directly into your project's `public/` directory (or document root):

```bash
cp bridge/omnifluxbridge.php /var/www/myapp/public/omnifluxbridge.php
```

---

## Apache Configuration

### 1. Using `VirtualHost` (VPS / Dedicated Server)

```apache
<VirtualHost *:80>
    ServerName myapp.example.com
    DocumentRoot /var/www/myapp/public

    SetEnv OMNIFLUX_APP   portal
    SetEnv OMNIFLUX_NODE  /usr/bin/node
    SetEnv OMNIFLUX_DEBUG 0

    <Directory /var/www/myapp/public>
        AllowOverride All
        Require all granted
        DirectoryIndex omnifluxbridge.php
        FallbackResource /omnifluxbridge.php
    </Directory>
</VirtualHost>
```

#### Running as a Specific User (`mpm-itk` on Apache `prefork`)

If your OmniFlux app writes to a local JSON database (`db.json`) or files inside `/var/www/myapp/`, you may want Apache and OmniFlux to run under your project user instead of `www-data`:

```bash
sudo apt install libapache2-mpm-itk
sudo a2enmod mpm_itk
sudo systemctl restart apache2
```

Then add `AssignUserID` inside `<VirtualHost>`:

```apache
<VirtualHost *:80>
    ServerName myapp.example.com
    DocumentRoot /var/www/myapp/public

    AssignUserID ori ori

    SetEnv OMNIFLUX_APP  portal
    SetEnv OMNIFLUX_NODE /usr/bin/node

    <Directory /var/www/myapp/public>
        AllowOverride All
        Require all granted
        DirectoryIndex omnifluxbridge.php
        FallbackResource /omnifluxbridge.php
    </Directory>
</VirtualHost>
```

*(Alternatively, without `mpm-itk`, grant write access to `www-data` only on your data directory, e.g. `chgrp -R www-data /var/www/myapp/db && chmod -R 775 /var/www/myapp/db`.)*

---

### 2. Using `.htaccess` (Shared Hosting / No Root)

Place this `.htaccess` in `public/` alongside `omnifluxbridge.php`:

```apache
SetEnv OMNIFLUX_APP  portal
SetEnv OMNIFLUX_NODE /usr/bin/node

DirectoryIndex omnifluxbridge.php
FallbackResource /omnifluxbridge.php
```

> **Note:** If your shared host does not allow `DocumentRoot` to point to `public/` and you must place `omnifluxbridge.php` in the main project folder, block direct browser access to internal files (and your compiled app file) in `.htaccess`:
> ```apache
> <FilesMatch "^(portal)$|\.(of|js|json|log|pid|port|lock)$">
>     Require all denied
> </FilesMatch>
> ```

---

## `SetEnv` Configuration Reference

| Variable | Required | Default | Description |
| :--- | :---: | :--- | :--- |
| `OMNIFLUX_APP` | **Yes** | — | Filename, relative path, or absolute path to your compiled OmniFlux executable (e.g. `portal` or `/var/www/myapp/portal`) or `.js` file. Compiled OmniFlux apps (`#!/usr/bin/env node`) without a `.js` extension are detected automatically. Relative names are resolved against `OMNIFLUX_CWD`, `DOCUMENT_ROOT`, the parent of `DOCUMENT_ROOT`, and the bridge directory. |
| `OMNIFLUX_NODE` | No | Auto-detected (`/usr/bin/node`, `/usr/local/bin/node`, or `node`) | Path to the Node.js binary when running a `.js` file or `#!/usr/bin/env node` OmniFlux executable. Ignored for native binaries without a Node shebang. |
| `OMNIFLUX_PORT` | No | Dynamic (`0`) | Force a specific fixed port on `127.0.0.1` instead of an automatically assigned free port. |
| `OMNIFLUX_CWD` | No | `dirname(OMNIFLUX_APP)` | Working directory for the OmniFlux process (where relative files like `db.json` and `views/` are resolved). |
| `OMNIFLUX_LOG` | No | `/tmp/omniflux_<dir>_<app>_<hash>.log` | Custom log file path (e.g. `/var/log/omniflux/myapp.log`). Falls back to `/tmp/...` automatically if the path is not writable. |
| `OMNIFLUX_DEBUG` | No | `0` | Set to `1` or `true` to render detailed `[BRIDGE]`, `[NODE / OMNIFLUX]`, and `[PROXY]` error diagnostics in the browser. Keep `0` in production. |
| `OMNIFLUX_STARTUP_TIMEOUT` | No | `10` | Seconds to wait for OmniFlux to open its listening port during cold start. |
| `OMNIFLUX_REQUEST_TIMEOUT` | No | `60` | Maximum seconds to wait for an HTTP response from OmniFlux. |

---

## Restarting Your App

You do **not** need SSH or `pm2` to restart your app after deploying an update:

1. **Automatic:** Overwriting the `OMNIFLUX_APP` file (`.js` or binary) automatically triggers a clean restart on the next incoming HTTP request.
2. **Manual:** Create or touch `restart.txt` in your app's working directory (`OMNIFLUX_CWD`):
   ```bash
   touch /var/www/myapp/restart.txt
   ```

---

## Debugging

Enable browser diagnostics temporarily in your `VirtualHost` or `.htaccess`:

```apache
SetEnv OMNIFLUX_DEBUG true
```

When an error occurs, the bridge displays:
- **Error Layer:** Whether the failure happened in `[BRIDGE]` (config/permissions), `[NODE / OMNIFLUX]` (app crash on startup), or `[PROXY]` (HTTP forwarding).
- **Context:** Running OS user, exact command executed, working directory, and log file path.
- **Log Tail:** The last 80 lines of the dedicated log file (`stdout` + `stderr`).

Remember to set `OMNIFLUX_DEBUG 0` (or remove it) in production.
