# iLoveIMG Watermark

Protect your images with automatic, easy-to-use watermarking.

## Description

**iLoveIMG Watermark** is a powerful, easy-to-use watermarking plugin designed to safeguard your images from unauthorized use. In just a few seconds, you can create highly customizable watermarks, combining image and text to prevent your images from being shared or displayed without your consent.

**Key Features:**

- **Text and Image Watermarks**: Add text or image watermarks anywhere on your photos.
- **Extensive Customization**: Adjust typography, font size, transparency, and rotation to personalize your watermark.
- **Batch Processing**: Watermark multiple images at once, saving time for more important tasks.
- **Popular Image Formats Supported**: Works with JPG, PNG, and GIF formats.
- **Media Library Protection**: Apply watermarks to images already uploaded to your WordPress media library.
- **Restore Option**: Automatically backs up images before applying a watermark, allowing you to restore the original version if needed.
- **Ease of Use**: Intuitive design for effortless image protection.

**Advanced Capabilities:**

- **Image Optimization**: Fully compatible with our Image Compression plugin to optimize images, improve page speed, and boost SEO.
- **eCommerce Friendly**: Perfect for WooCommerce, NextGen Gallery, and other eCommerce solutions.
- **Privacy Focused**: No data is stored or collected. Complies with GDPR.
- **Freemium Service**: Use up to 2500 credits per month for free. Need more? Subscribe to [Premium](https://iloveapi.com/pricing) or buy a [prepaid package](https://iloveapi.com/pricing).

Ensure your online images are protected from unauthorized use with iLoveIMG Watermark plugin.

## Installation

### From the WordPress Admin Panel:
1. Navigate to **Plugins > Add New**.
2. Search for "iLoveIMG" and click **Install Now**.
3. After installation, activate the plugin from your **Plugins page.**

### Manual Installation:
1. Upload the `watermark-protect-images` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to the plugin settings page and create a free account or log in with an existing iLoveAPI account.
4. Configure the settings as per your requirements.

## Frequently Asked Questions

### Can I use the plugin for free?
Yes, free users have up to 2500 credits per month. Once you reach this limit, you will need to wait until the next month or purchase credits.

### Can I make a one-time payment?
Absolutely. You can buy a prepaid package with credits that never expire.

### What happens to my original images?
iLoveIMG creates backups of your original images before watermarking. You can restore them anytime.

### Do I need coding skills to use this plugin?
No. The plugin is designed for users of all skill levels, requiring no technical knowledge.

### How can I optimize my photos?
You can install the iLoveIMG Image Compression plugin to optimize your site images for faster load times.

### Which image formats are supported?
The plugin supports watermarking for JPG, PNG, and GIF formats.

### Do you have a REST API?
Yes! This plugin is powered by our API, and you can integrate it into your own software. Learn more about the [iLoveAPI](https://iloveapi.com).

### How do you ensure the privacy of my images?
We comply with the GDPR and use end-to-end encryption. Files are automatically deleted from our servers within a time range of 1 to 24 hours, depending on your user status. Read more in our [Privacy Policy](https://www.iloveimg.com/help/privacy) and [Terms and Conditions](https://www.iloveimg.com/help/terms).

## Development setup

This plugin commits `vendor/` in production mode (no dev dependencies in the autoloader).

- **Local development**: run `composer install` to install all dependencies (including dev), then `composer run autoload-dev` to regenerate the autoloader with dev packages included.
- **Before committing `vendor/`**: run `composer run autoload-prod` (alias for `composer dump-autoload --no-dev`) to strip dev references from the autoloader. The CI guard in `.github/workflows/phpstan.yml` will fail the build if `vendor/` is committed with dev-only entries (e.g. phpstan) still present.

### Plugin version sent to the iLoveIMG API

Every request to the iLoveIMG API carries a `v` parameter that identifies the client as `<plugin-slug>.<plugin-version>`, e.g. `iloveimg-wp-watermark.3.0.0`. It reflects the version of **this plugin** (not of the `iloveimg-php` SDK) and names the project explicitly, so the API can tell which plugin and version is calling. The sibling plugins use the same format with their own slug (`ilovepdf-wp.X.Y.Z`, `iloveimg-wp-compress.X.Y.Z`).

- The value is built in `ilove-img-watermark.php` from `Ilove_Img_Wm_Plugin::VERSION` (`ILOVE_IMG_WM_API_CLIENT_VERSION = 'iloveimg-wp-watermark.' . Ilove_Img_Wm_Plugin::VERSION`).
- Direct calls to `api.ilovepdf.com/v1/user` (login and register in `admin/Ilove_Img_Wm_Serializer.php`, account data in `admin/Ilove_Img_Wm_Plugin.php` and `admin/views/account.php`) add `v` themselves.
- Calls made through the `ilovepdf/iloveimg-php` SDK (watermark tasks) use `Iloveimg::setClientVersion()`. **This method is not in the upstream SDK**: the SDK hardcodes `v` as `php.X.Y.Z`. It is added by `patches/iloveimg-php-client-version.patch`, which [`cweagans/composer-patches`](https://github.com/cweagans/composer-patches) applies on every `composer install` (local and CI). `composer-exit-on-patch-failure` is on, so a build fails if the patch stops applying. The bootstrap sets a default, and each Process class re-sets it right before creating a task, because the SDK class (and its static) is shared with sibling iLove plugins when several are active.

When updating `ilovepdf/iloveimg-php` (it is required as `dev-master`, so **any** `composer update` that touches it can move it to a new commit and must be checked):

1. Run `composer update ilovepdf/iloveimg-php` and check the output says `Applying patches for ilovepdf/iloveimg-php`.
2. If the patch fails, regenerate it against the new SDK version: replace every live `self::VERSION` used as `v` with `self::getClientVersion()` (in `Iloveimg.php` and `ImageTask.php`) and keep the `setClientVersion()` / `getClientVersion()` methods in `Iloveimg.php`.
3. If the upstream SDK ever ships its own way to set the client version, drop the patch and `cweagans/composer-patches`, and call the upstream method instead.

### Release checklist: version number

On every release, bump the version in all of these places so they match:

- `ilove-img-watermark.php`: the `Version:` header, and `Ilove_Img_Wm_Plugin::VERSION` in `admin/Ilove_Img_Wm_Plugin.php`.
- `README.txt`: `Version:` and `Stable tag:`, plus a new entry in the changelog.
- `composer.json`: `version`.
