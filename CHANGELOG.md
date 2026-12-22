# Changelog — Aazovo HRMS Client Deployment

## [1.0.0] - 2026-12-22
### Added
- Initial source-protected client deployment architecture (`Laravel 13.43.0` + compiled `React/Vite` SPA bundle).
- Non-destructive client installer (`installer/install.sh` and `installer/install.php`) with PHP `>= 8.3`, extension, permission, and PDO database preflight checks.
- Configurable PHP bytecode encoding pipeline (`deployment/encoding-config.json` and `deployment/encode-php.sh`) supporting ionCube (with PHP 8.3/8.4/8.5 target validation) and explicit dev-test mode separation.
- Automated build, security validation (secret & forbidden-file detection), versioned ZIP+SHA256 packaging, and isolated client GitHub release scripts (`deployment/`).
- Optional client licensing module (`config/license.php`, `LicenseService`, `ValidateClientLicense`, `php artisan license:verify`) with offline grace period and domain/installation verification.
