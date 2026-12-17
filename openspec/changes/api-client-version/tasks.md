# Tasks: Send the plugin version to the iLoveIMG / iLovePDF APIs

Branch: `feature/api-client-version` (from `feature/php84-migration`)

## 1. Infrastructure

- [x] 1.1 Add `cweagans/composer-patches` `^1.7` to `composer.json` (`require`, `allow-plugins`) and set `extra.composer-exit-on-patch-failure: true`.
- [x] 1.2 Create `patches/iloveimg-php-client-version.patch` (adds `Iloveimg::setClientVersion()` / `getClientVersion()`, replaces live `self::VERSION` used as `v` in `Iloveimg.php` and `ImageTask.php`) and register it under `extra.patches`.
- [x] 1.3 `composer update cweagans/composer-patches --with-dependencies` (lock only that package; keep `iloveimg-php` at the locked ref) and confirm the patch applies.
- [x] 1.4 Exclude `/patches` from the release zip (`.distignore`).

## 2. Implementation

- [x] 2.1 Define `ILOVE_IMG_WM_API_CLIENT_VERSION` in `ilove-img-watermark.php` from `Ilove_Img_Wm_Plugin::VERSION`; call `Iloveimg::setClientVersion()` on load.
- [x] 2.2 Send `v` in the login and register request bodies (`admin/Ilove_Img_Wm_Serializer.php`).
- [x] 2.3 Send `v` as a query arg on both account-data GETs (`admin/Ilove_Img_Wm_Plugin.php`, `admin/views/account.php`).
- [x] 2.4 Call `Iloveimg::setClientVersion( ILOVE_IMG_WM_API_CLIENT_VERSION )` right before each SDK task is created in `admin/Ilove_Img_Wm_Process.php` (Watermark task) (design AD-5: shared static across sibling plugins).

## 3. Documentation

- [x] 3.1 README: client version format, patch mechanism, SDK update steps.
- [x] 3.2 README: release checklist for the version number (header, `Ilove_Img_Wm_Plugin::VERSION`, `README.txt`, `composer.json`).
- [x] 3.3 CHANGELOG `[Unreleased]` entry.

## 4. Verification

- [x] 4.1 `php -l` on changed PHP files; `grep` the patched vendor files for `getClientVersion`.
- [x] 4.2 Quality gates: `phpstan`, `phpcs` on changed files.
- [x] 4.3 Confirm `composer install --no-dev --no-scripts` (release build) still applies the patch.
- [ ] 4.4 Manual: requests carry `v=iloveimg-wp-watermark.3.0.0` (SDK task + login/register + account data).
- [x] 4.5 With BOTH plugins active, each plugin's SDK task requests carry its own `v` (compress → `iloveimg-wp-compress.*`, watermark → `iloveimg-wp-watermark.*`).
