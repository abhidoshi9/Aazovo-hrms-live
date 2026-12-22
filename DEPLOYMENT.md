Aazovo HRMS - Simple Server Installation Guide

Follow these steps to install Aazovo HRMS on cPanel or a Linux VPS (Apache / Nginx).


Before You Start (Server Requirements)

- PHP: 8.3 or higher (8.3, 8.4, or 8.5)
- Database: MySQL 8.0+ or MariaDB 10.6+
- PHP Extensions: pdo_mysql, mbstring, openssl, tokenizer, xml, ctype, json, fileinfo, curl, dom (recommended: bcmath, gd, intl, zip)
- ionCube Loader: Only needed if release-manifest.json says "php_encoding": "ioncube" (PHP 8.3/8.4 needs Loader 14.4+; PHP 8.5 needs Loader 15.5.0+)


Step 1: Upload the Project Files

Upload or clone the files into a folder outside public_html (for example /home/USERNAME/aazovo-hrms).

Using the ZIP file:

    mkdir -p /home/USERNAME/aazovo-hrms
    shasum -a 256 -c aazovo-hrms-client-1.0.0.zip.sha256
    unzip aazovo-hrms-client-1.0.0.zip -d /home/USERNAME/aazovo-hrms

Or using Git:

    git clone <CLIENT_REPO_URL> /home/USERNAME/aazovo-hrms
    cd /home/USERNAME/aazovo-hrms
    git checkout v1.0.0


Step 2: Create the Database

1. Open cPanel -> MySQL Databases (or MySQL CLI on VPS).
2. Create a new database (example: aazovo_hrms).
3. Create a database user with a strong password.
4. Give that user All Privileges on the database.


Step 3: Set Up .env

Copy .env.example to .env:

    cd /home/USERNAME/aazovo-hrms
    cp .env.example .env

Open .env and fill in your server details:

- APP_URL=https://hrms.yourdomain.com
- DB_DATABASE=your_db_name
- DB_USERNAME=your_db_user
- DB_PASSWORD=your_db_password
- MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS (for emails)
- LICENSE_ENABLED, LICENSE_KEY, LICENSE_DOMAIN (only if licensing is provided)


Step 4: Run the Installer

From SSH or cPanel -> Terminal:

    cd /home/USERNAME/aazovo-hrms
    bash installer/install.sh --migrate --seed

This automatically:
- Checks PHP version and extensions
- Sets folder permissions (storage/ and bootstrap/cache/)
- Generates APP_KEY (if empty)
- Tests the database connection
- Runs safe database migrations and initial seed data (migrate --force --seed)
- Links public/storage and builds caches

(For future updates on an existing database, run bash installer/install.sh --migrate without --seed.)


Step 5: Point Your Domain to public/

Your domain Document Root must point to the public folder, not the main folder:

    /home/USERNAME/aazovo-hrms/public

- cPanel: Go to Domains -> change Document Root to /home/USERNAME/aazovo-hrms/public.
- Nginx VPS: Set root /home/USERNAME/aazovo-hrms/public; with:

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }


Step 6: Set Up Cron Jobs

Add this in cPanel -> Cron Jobs (runs every minute for scheduled tasks):

    * * * * * cd /home/USERNAME/aazovo-hrms && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1

If using background queues (QUEUE_CONNECTION=database), also add a worker cron (or Supervisor on VPS):

    */2 * * * * cd /home/USERNAME/aazovo-hrms && /usr/local/bin/php artisan queue:work database --stop-when-empty --tries=3 >> /dev/null 2>&1


Step 7: Check That Everything Works

1. Open https://hrms.yourdomain.com in your browser — you should see the login page.
2. Open https://hrms.yourdomain.com/up — you should see a healthy 200 OK page.
3. Optional server check command:

    cd /home/USERNAME/aazovo-hrms
    php installer/install.php --preflight
    php artisan license:verify


Updating to a New Version Later

1. Pull the new tag (git fetch --tags && git checkout vX.Y.Z) or extract the new ZIP (do not overwrite .env or storage/).
2. Run:

    cd /home/USERNAME/aazovo-hrms
    bash installer/install.sh --migrate
