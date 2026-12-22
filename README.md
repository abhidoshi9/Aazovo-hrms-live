Aazovo HRMS

Production deployment package for Aazovo HRMS (Laravel 13 + compiled React frontend).


Quick Server Setup

1. Clone this repository or extract the release ZIP outside public_html (for example /home/USERNAME/aazovo-hrms).
2. Create a MySQL 8.0+ or MariaDB 10.6+ database and user.
3. Copy .env.example to .env and configure your APP_URL, database credentials, mail settings, and optional LICENSE_* values.
4. Run the installer from SSH or cPanel Terminal:

    bash installer/install.sh --migrate --seed

5. Point your domain Document Root to the public directory:

    /home/USERNAME/aazovo-hrms/public

6. Add the Laravel scheduler cron job (and queue worker cron if QUEUE_CONNECTION=database).

See DEPLOYMENT.md for complete step-by-step installation, cron setup, updates, and verification commands.


Included Files

- app/, bootstrap/, config/, database/, resources/, routes/, vendor/ : Laravel production runtime
- public/ : Entry point (index.php), Apache rewrite rules (.htaccess), and compiled frontend assets
- installer/ : Non-destructive environment validator and setup scripts (install.sh, install.php)
- DEPLOYMENT.md : Server installation and upgrade instructions
- CHANGELOG.md : Release notes
- LICENSE.txt : Commercial license notice
- release-manifest.json : Build metadata and version information


Requirements

- PHP 8.3 or higher (8.3, 8.4, or 8.5)
- Required PHP extensions: pdo_mysql, mbstring, openssl, tokenizer, xml, ctype, json, fileinfo, curl, dom
- Recommended PHP extensions: bcmath, gd, intl, zip
- If php_encoding in release-manifest.json is "ioncube", install the matching ionCube Loader for your PHP version.
