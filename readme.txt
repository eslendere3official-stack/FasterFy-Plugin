=== FasterFy — Pro Media Optimizer ===
Contributors: fasterfy
Tags: webp, avif, image optimization, alt text, performance
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Convert your images to WebP or AVIF, compress PNG, clean up SVG and write alt text with AI. Every original can be restored.

== Description ==

FasterFy makes the images you already have, and the ones you upload from now on, much lighter. It replaces each image with a modern version, updates its links across your site and keeps the original so you can go back at any time.

**What it does**

* **WebP and AVIF**: converts JPG and PNG files on your own server, with Imagick or GD. If the new file is not smaller, the original stays.
* **PNG compression**: reduces the number of colors and keeps transparency.
* **SVG cleanup**: removes scripts, dangerous links and design metadata.
* **Your whole library**: processes old images in batches, in the background. You can pause, resume or stop at any time.
* **Links stay in place**: thumbnails, posts, custom fields, widgets and page builder data are updated to the new file.
* **Restore in one click**: one image or the whole library.
* **Easy mode**: opens on one screen with two steps, optimize the images and write their texts. The full panel is one click away.
* **Alt text with AI (optional)**: writes alt text, titles, captions and descriptions for the images you select, with the AI provider you choose and your own API key.
* **Simple or Advanced interface**: one button, or every setting.

There are no quotas, credits or limits on the number of images.

**FasterFy Pro**

A separate paid version adds:

* The AI is included: no key and nothing to set up, with a yearly number of images.
* AI texts for the whole library in one go, and for every new image you upload.
* File names written for SEO, with their links updated across your site.
* A check for sensitive content before an image is sent to the AI.
* Folders and images that FasterFy must leave untouched.

Available in English and Spanish.

== Installation ==

1. In WordPress, go to Plugins > Add New, search for FasterFy, install it and activate it.
2. Open **FasterFy** in the admin menu.
3. Click **Optimize** and, if you want, **Write texts**.

**Server requirements**

* PHP 8.0 or higher.
* Imagick (recommended) or GD, with WebP or AVIF support. The Overview screen shows what your server supports.
* For the AI texts: an API key from Google (there is a free one), OpenAI or a compatible provider.

== Frequently Asked Questions ==

= Is it safe? It changes my files =

Before changing an image, FasterFy saves a copy of the original in `wp-content/uploads/fasterfy-backups`. If the copy cannot be made, the image is not touched. As with any plugin that changes your library, keep a full backup of your site as well.

= Do I need AI or an API key? =

No. Converting, compressing and restoring images works without AI and without an account.

= Where is my API key stored? =

Encrypted in your database, using the security keys of your WordPress installation. It is never shown again in the panel.

= Can I close the tab while it works? =

Yes. The work continues on your server in the background.

= What happens if I uninstall it? =

Your optimized images stay in place. If you want the originals back, use **Restore all** before uninstalling.

= My server does not support AVIF =

Set the target format to **Automatic** and FasterFy will use the best format your server can create.

== External services ==

= AI that writes the texts =

FasterFy does not contact any AI service unless you turn on text generation and enter an API key.

When you do, FasterFy sends to the AI service address you set up in the **SEO & Texts** tab:

* a reduced copy of each image you ask it to describe, to write its texts,
* the categories or tags related to the image, as context, and the language you chose,
* your API key, to identify your account with the provider.

This happens only when you click an action that writes texts. Connecting or testing a key only sends the key and a short test message.

The easy mode recognizes who your key belongs to and sets the address:

* Google (`https://generativelanguage.googleapis.com`): [terms](https://ai.google.dev/gemini-api/terms), [privacy policy](https://policies.google.com/privacy). With a free key, Google may use what it receives to improve its products.
* OpenAI (`https://api.openai.com/v1`): [terms of use](https://openai.com/policies/terms-of-use/), [privacy policy](https://openai.com/policies/privacy-policy/).

If you enter the address of another provider, its own terms and privacy policy apply.

= Freemius: notices, licenses and payments =

The first time you open FasterFy, it asks if you want security and update notices by email. Only if you accept, it sends to [Freemius](https://freemius.com) your name and email, the address, name and language of your site, your WordPress, PHP and FasterFy versions, and, unless you uncheck it, the list of your plugins and themes. If you skip it, everything works the same.

Freemius also handles the purchase if you decide to buy FasterFy Pro, and checks its license. [Terms](https://freemius.com/terms/), [privacy policy](https://freemius.com/privacy/).

== Developer Hooks ==

* `fasterfy_ai_provider` (filter): register your own AI provider.
* `fasterfy_moderation_verdict` (filter): check an image before it is sent to the AI.
* `fasterfy_texts_applied` (action): runs after the texts of an image are written.
* `fasterfy_upload_mode` (filter): change what happens to a new image.
* `fasterfy_is_excluded` and `fasterfy_pending_where` (filters): leave images out.
* `fasterfy_own_hosts` (filter): other domains your images are served from, such as a CDN.
* `fasterfy_files_replaced` (action): runs after the links of an image are updated.
* `fasterfy_booted` (action): runs when the plugin has loaded.

== Changelog ==

= 1.5.0 =
* New: FasterFy Pro is activated with a license, and it gets its updates from the WordPress dashboard. Free features do not need one.
* New: you can choose to get security and update notices by email. It is optional.

= 1.4.2 =
* New: when the easy mode steps are done, a button in the center takes you to the full panel.
* Fixed: long texts showed a cut line under "Latest texts".

= 1.4.1 =
* Fixed: when a Google model does not answer in time, FasterFy tries another one, and it keeps your key even if they are all busy.
* Fixed: two scroll bars on sites with a long admin menu. Now only the page scrolls.
* Improved: connection errors are explained in plain words.

= 1.4.0 =
* New: easy mode. The first screen shows how many images you have and two steps: optimize them and write their texts. The full panel is one click away.
* New: connect the AI by pasting your Google or OpenAI key. FasterFy recognizes the service and sets it up.
* Improved: when a Google model is overloaded, FasterFy tries another one with the same key, and repeats the request if they are all busy.
* Improved: AI errors are explained in plain words and in your language.
* Improved: bulk texts fill in what is missing and no longer replace the ones you wrote.
* Improved: if your key or credit fails, the work pauses instead of marking every image as failed.
* Improved: the AI now sees white logos on a transparent background.
* Changed: titles are now written by default. The caption has its own switch, off by default, because some galleries show it to visitors.

= 1.3.1 =
* Changed: the suggested AI models are now gpt-6-luna (OpenAI) and gemini-3.8-flash (Google). OpenAI retires gpt-4o-mini on January 14, 2027, and Google no longer gives gemini-2.5-flash to new accounts.
* Improved: FasterFy adapts the request when a model rejects a setting, so newer models work too.
* Improved: "Test connection" now checks the chosen model and shows the provider's message if it fails.

= 1.3.0 =
* Changed: FasterFy now has a free version and a Pro version. Optimizing and restoring the whole library is free, and so are the AI texts for the images you select.
* Changed: the interface modes are now called Simple and Advanced.
* Removed: AI credits and the "Maximum concurrency" setting, which had no effect.

= 1.2.0 =
* New: FasterFy is now in English, with a full Spanish translation for every Spanish-speaking country.
* New: new sites write the image texts in the language of the site.
* Fixed: the Library and the Logs did not load on sites with plain permalinks.
* Improved: image status is shown in words, in your language.
* Removed: the "Keep original as backup" switch, which had no effect. The original is always kept.
* Removed: the "FasterFy Cloud" provider option, which was not available.

= 1.1.0 =
* Fixed: thumbnails, large images, Elementor designs and widgets kept pointing to deleted files after optimizing. Links broken by earlier versions are repaired automatically when you update.
* Fixed: if the backup fails, the image is no longer changed.
* Fixed: renaming an image no longer changes the links of images with a similar name.
* Fixed: images that fail are shown as failed instead of optimized.
* Fixed: SVG files from Illustrator are now cleaned.
* Fixed: the queue always finishes, and respects pauses and exclusions.
* Fixed: restoring an image also restores its title, caption and description, unless you edited them later.
* New: redesigned panel with a Help tab, and a mobile version.

The full history is in CHANGELOG.md.

== Upgrade Notice ==

= 1.1.0 =
Fixes broken image links left by earlier versions. Updating is strongly recommended.
