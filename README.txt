=== iLoveIMG Watermark ===
Plugin Name: iLoveIMG Watermark
Version: 3.0.0
Author: iLovePDF
Author URI: https://www.iloveimg.com/
Contributors: iLovePDF
Tags: watermark, image protection, photography, picture, e-commerce
Requires at least: 6.1
Tested up to: 7.2
Stable tag: 3.0.0
Requires PHP: 8.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protect your images with automatic, easy-to-use watermarking.

== Description ==

Protect your images from theft. Now you can get a powerful, easy to use, and reliable Watermark plugin for your image protection needs. With full automation and powerful features, iLoveIMG makes it easy to prevent unauthorized usage of your images by helping you create highly customized watermarks in just a few seconds. 

Create custom watermarks combining image and text and protect your images from being shared or featured without owner consent.

Trust reliable developers. **iLoveIMG Watermark** is brought to you by the same developers of iLoveIMG.com, popular image editor trusted by millions. 

**If you are looking for the best watermarking tool, iLoveIMG plugin comes packed with plenty of features.**

- **Text and image watermarks** - Place image or text watermarks anywhere on your photo.
- **Plenty of custom settings** - Adjust typography, font, size, transparency, and rotation to personalize watermark.
- **Bulk protection** - Batch protect your images in a single click and save time for more important concerns. 
- **Popular image formats supported** - Watermark JPG, PNG and GIF to ensure fast site navigation. 
- **Extensive coverage** - Protect images already uploaded to Media Library.
- **Restore option** - Image backup is created before watermark is added. 
- **Incredibly easy to use** - Designed with ease of use in mind.

**Beyond the basics, iLoveIMG is a fully compatible and extendable image watermarking plugin.**

- **Optimization option available** - Full Compatible with our Image Compressor plugin. Optimize your Wordpress images and make your site load faster to boost search engine ranking.
- **Good for eCommerce** - Works great for eCommerce websites using WooCommerce, NextGen Gallery and other plugins for e-commerce. 
- **Security first** - Your data is not stored nor collected on our services. We are GDPR compliant.
- **Frequent updates** - Get a stable and frequently updated image compression plugin.
- **Freemium service** - Freely up to 2500 credits per month. Need more? Subscribe our Premium plan (https://iloveapi.com/pricing) or buy a prepaid package (https://iloveapi.com/pricing) to use at your convenience.

With online images being shared and re-shared all over the Internet, it's easy to lose track of the original author. iLoveIMG Watermark plugin helps you protect the rights of your online photos. 

== Installation ==

From your Admin panel:
1. Visit Plugins > Add New.
2. Search for **iloveIMG** and press the **Install Now** button.
3. Activate the plugin from your Plugins page.

Manual:
1. Upload `watermark-protect-images` to the `/wp-content/plugins/` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Create a free account in the plugin settings page, or use your existing one
4. Configure the plugin as you like

== Frequently Asked Questions ==

**Can I use the plugin for free?**

Absolutely. As a free user, we let you process your first 2500 monthly credits. Once this limit is reached, you cannot compress new images until next month unless you purchase credits.

**Can I make a one-time payment?**

Yes, you can. You can buy a pre-paid package, which will never expire.

**What happens with my original images?**

iLoveIMG automatically replaces your uploaded images with an optimized version.

**Do I need to have coding skills to use iLoveIMG Plugin?**

Absolutely not. You can watermark image galleries without any coding or technical knowledge. We like to make things easy.

**How can I optimize my photos?**

Get Image Compression Plugin by iLoveIMG to optimize your site images and speed up your website.  

**Which formats can be protected?**

iLoveIMG Watermark plugin can optimize images in JPG, PNG and GIF format. 

**Do you have an API REST?**

Yes, in fact this plugin is powered by our API. And you can integrate our image optimization tools into your software apps too! Learn more about [iLoveAPI for developers](https://iloveapi.com).

**Do you care about the privacy of my images?**

All our servers are strictly monitored as we comply with the European Data Privacy Regulation, one of the highest standards in the EU.  All uploaded files use https/SSL and include our end-to-end encryption for further privacy of your data. 

Moreover, all processed files are automatically deleted from our servers after being processed in a time range of one, two and twenty-four hours (depending on your user status). You can check detailed info at our [Privacy Policy](https://www.iloveimg.com/help/privacy) and our [Terms and Conditions](https://www.iloveimg.com/help/terms)

== Screenshots ==

1. Account settings and tool configuration.
2. Configure Watermark IMG.
3. Backup available.
4. Image listing page.

== Changelog ==
= 3.0.0 =
Improved
* Raised the minimum PHP requirement to 8.3. The plugin is now developed and analysed against PHP 8.4.
* Added PHPCompatibility rulesets to the coding standards and static analysis tooling.
* Confirmed compatibility with WordPress 7.2.

Security
* Bumped transitive dependency firebase/php-jwt to v7.3.1 to resolve known CVEs.
* Added Content-Type allow-list and byte-size cap guard before decoding remote watermark images.

Fixed
* Updated bundled libraries to patch reported vulnerabilities in guzzlehttp/guzzle and guzzlehttp/psr7.

= 2.3.1 =
Security

Fixed SQL injection in the media list table sort (orderby/order parameters are now restricted to an allowlist of columns and ASC/DESC).
Added capability (manage_options) and nonce checks to the restore-all, clear-backup, and set-watermark-image AJAX handlers.

= 2.3.0 =
Improved

Improvements to all existing features.
Update of translation template file.
New available languages have been added (ar, bg, ca, de, el, es, fr, hi, id, it, ja, ko, ms, nl, pl, pt, ru, sv, sw, th, tr, uk, vi, zh_CN, zh_TW).
Update of libraries.
Update of PHP to ^8.2
Compatibility with Wordpress 6.9.

= 2.2.12 =
Improved
* Update Libraries.

= 2.2.11 =
Improved
* Update Libraries.
* Added text strings and updated translation files.
* Refactoring.

Fixed
* Incorrect closing HTML tag.

= 2.2.10 =
Improved
* Update Libraries.
* CSS optimized.
* Added bulk compression functionality compatible with WordPress core.
* Improvement in details box.
* Enhanced titles.
* Refactoring.

Fixed
* Problem with class in charge of translations.
* Before watermarking an image, the file type is checked.
* SUV images are not regenerated when all images are restored from backup.

= 2.2.9 =
Improved
* Update Libraries.
* CSS optimized.

= 2.2.8 =
Improved
* library compatibility with PHP 7.4

= 2.2.7 =
Improved
* Update Libraries.

= 2.2.6 =
Improved
* Update Libraries.
* The template for translations (POT) has been created.
* A new available language has been added (Spanish).

= 2.2.5 =
Improved
* Update Libraries.

Fixed
* Thumbnails and other intermediate sizes that came from a PDF file were watermarked.

= 2.2.4 =
Improved
* Compatibility with WordPress 6.7
* Update Libraries.
* Sweetalert library removed.
* Improved multisite support.

Fixed
* The 'Restore All' and 'Clear Backup' buttons were not disabled when there no files to restore.
* When editing files, when the functionality was disabled, the watermark button was still shown.
* The 'Position' button does not work correctly when a point in the final row is selected.
* Improved File URL handling in the multisite watermark process.

= 2.2.3 =
Fixed
* Fixed an issue with vendor dependencies.

= 2.2.2 =
Improved
* It is previously checked if there is any error in the call to wp_remote_get.
* Update Libraries.
* Improved texts.
* Compatibility with WordPress 6.6.2

Fixed
* Fixed an issue with vendor dependencies.
* Fixed warning for key 'iloveimg_field_text_family'.
* Fixed link and text to 'Bulk Watermark'.

= 2.2.1 =
Improved
* Update Libraries.
* Improved error handling when a credential issue occurs.
* Improved readme texts.

= 2.2.0 =
Improved
* Update Libraries.
* Now IloveIMG will use credits to process the files.
* Now iloveimg accounts have been migrated to ilovepdf.
* Improved the function to restore all files.

Fixed
* When autowatermark is activated and you wanted to restore a specific file, it was watermarked again.

= 2.1.0 =
Added
* Functionality to restore images individually.

Improved
* Update Libraries.
* Time limit is set for PHP when it is less than 300.
* On the individual page of a file, iloveimg watermark buttons are now displayed whenever the file is a IMAGE.

Fixed
* Fixed a problem with restoring files and cleaning backups.

= 2.0.3 =
Added
* Update libraries.
* Assets files were optimized.

= 2.0.2 =
Added
* Update iloveimg-php library

= 2.0.1 =
Added
* Improved class loading.

Fixed
* check if key iloveimg_field_image exist.

= 2.0.0 =
Changed
* Minimum Support WP Version to 5.3
* Minimum Support PHP to 7.4
* Support WP 6.4.1

Fixed
* catch processing error for php 8.

= 1.0.4 =
Changed
* Formatting and comment files according to php/wordpress standards.
* remove comments.
* dirname() to __DIR__ constant.
* constant names in uppercase.
* function names is not snake case format.
* classes name with prefix and capital letter.
* variables name is not snake case  format and include prefix.
* classes files rename.
* Use Yoda Conditions to check.
* hook names with prefix.
* Increment operators.
* gmdate() instead date().
* change from json_encode() to wp_json_encode().
* change from unlink() to wp_delete_file().
* Use WP_Filesystem.
* Update iloveimg-php library to V1.1.16

Added
* missing documentation.
* Missing Domain text.
* Escape/sanitize data.
* using strict comparison for in_array.

Fixed
* Logical operator "and" changed to "&&"
* Logical operator "or" changed to "||"
* Visibility must be declared on method.
* Assignments must be the first block of code on a line.
* Loose comparisons are not allowed.
* Fix conversion from number string to int.
* Check if superglobal variables exist.
* name of function.
* Error checking.
* Noce verification.
* Serialized data has known vulnerability problems with Object Injection. Changed to JSON Encode.
* Variables $height, $width, $options_value, $ilove_img_wm_is_logged not be defined.
* Negated boolean expression is always true.
* An infinite loop was generated. The method itself called itself every time the process failed.
* on some servers, the $path_file variable did not contain the correct url.

= 1.0.3 =
* Synchronize repositories

= 1.0.2 =
- Fix: Bug fixes

= 1.0.1 =

- Fix: Bug fixes