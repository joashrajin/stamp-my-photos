=== Stamp My Photos ===
Contributors: joashrajin
Tags: watermark, photos, images, logo, media library
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Puts your own logo or text on your photos, on every new upload or on photos you already have. You can change it or take it off later.

== Description ==

Stamp My Photos puts a small mark in the bottom corner of your photos. You choose the logo, the text and the colours when you set it up. Until you have saved those settings, no photo is touched.

**Four styles**

* **Text with your logo**: your text in bold type with a thin hard shadow, and your logo in front of it if you have one.
* **Logo only**: your logo in its own colours, or in one colour that suits the photo.
* **Label**: a small tag with your text and the year the photo was taken.
* **Date stamp**: a film-camera line with your text and the date.

The plugin looks at the corner of each photo and picks light or dark text, so the mark stays readable on a bright sky and on dark bush. You can also fix it to light or dark.

**New uploads**

JPEG and WebP photos are stamped as they arrive, before WordPress makes the smaller sizes, so every size carries the mark. This covers the Media Library, the block editor, the REST API and the WordPress apps. You can switch it off and stamp photos by hand instead.

Before a new photo is stamped, a clean copy of it goes to a private folder under a random name, so you can change or remove the mark later. The copies use extra disk space. You can switch them off, but then the mark on a new photo is there to stay, so keep your originals.

To publish a photo without the mark, end its file name with "-nowm" (for example "beach-nowm.jpg").

**Photos you already have**

* In the Media Library's list view, select photos and choose "Add watermark", "Update watermark" or "Remove watermark" under Bulk actions.
* In the grid view and on the image edit screen, use the Watermark field.
* If older photos already carry a mark you made by hand, set a date under Existing images in the settings. "Add watermark" then skips photos uploaded before it when you run it as a bulk action. The day starts at midnight in your site's time zone.

The clean files are kept, and "Remove watermark" puts them back. The plugin writes the stamped photo under a new file name, so browsers and image CDNs do not keep showing the old one, and updates the posts and pages that use it.

**Changing the mark**

When you save a new design, photos that are already stamped keep their old mark until you choose "Update watermark" for them. Each one is then stamped again from its clean copy.

**Good to know**

* Camera data is kept, and so is the colour profile of colour (RGB) photos.
* PNG, GIF, SVG, HEIC and AVIF files and animated WebP files are left alone, and so are photos smaller than the size you set.
* Images that other plugins, importers or free photo libraries such as Openverse bring in are left alone, because they may be someone else's work. So are photos that visitors send through a form, such as a review, a contact form or an avatar. You can change this in the settings.
* New photos uploaded as WooCommerce downloadable files are left alone, so your buyers get a clean file.
* The year and date are the camera's "date taken". If the photo has none, it is another date in its data, such as the day it was scanned. If it has none of those, it is a date in the file name. Without any of them, no date is printed.
* The fonts have most Latin, Greek and Cyrillic letters, but the date stamp style has no Vietnamese ones. For other letters, use a PNG image of your text as the logo.
* The plugin sends nothing to other servers and collects no data.

== Installation ==

1. Install and activate the plugin.
2. The setup screen opens. You can also find it under Settings > Stamp My Photos.
3. Choose a style, your logo, your text and your colours, and check the preview.
4. Save. New photos are stamped from then on.

== Frequently Asked Questions ==

= What kind of logo works best? =

A PNG with a transparent background, up to 2000 by 2000 pixels.

= Why does the plugin leave characters out of my text? =

The fonts that come with it have most Latin, Greek and Cyrillic letters, but the date stamp style has no Vietnamese ones. Emoji, other scripts such as Arabic, Hebrew or Japanese, and some rarer letters would print as question marks. Make a PNG image of your text and use it as the logo instead.

= Can I change the watermark on photos that are stamped already? =

Yes. Save the new design, open the Media Library in list view, select the photos and choose "Update watermark" under Bulk actions. This needs a clean copy of the photo.

= Can I upload a stamped photo again? =

Upload your own original instead. The plugin recognises a full-size file that it stamped, but on some servers not the smaller sizes, so a smaller one saved from your site could get a second mark.

= Can I take the watermark off again? =

Yes, when there is a clean copy of the photo. There is none if "Keep a clean copy of each photo" was off when the photo was uploaded, or the copy could not be written (the settings screen then lists the problem), or "Delete the unwatermarked files" was on when you stamped it from the Media Library. In that case, upload the original again.

= Are the clean files public? =

The clean copies of new uploads are in the folder stamp-my-photos inside your uploads folder. Their names are random and appear nowhere on your site, and Apache servers refuse to open the folder.

When you stamp a photo that was already in the Media Library, its clean files stay where they are under their old names, so someone who knows the old address can still open them. Switch on "Delete the unwatermarked files" if you do not want that. The watermark can then no longer be changed or removed. A clean file that something on your site still uses, such as a widget or a custom field, is kept, and the settings screen lists it. A plugin that makes its own copies of your photos, as some gallery plugins do, keeps its copies.

= Why does a cropped thumbnail not show the mark? =

Square thumbnails cut off the edges of a photo, and the mark sits near an edge. The full photo and every uncropped size carry it.

= Which places are updated when I stamp an existing photo? =

Posts, pages, synced patterns and templates, and their revisions. Image addresses in excerpts, widgets, custom fields, page builders and other plugins' settings keep pointing to the old file, so that file stays on the server, also when you update or remove a watermark. Sliders and other plugins that keep their content in tables of their own are checked too. If the plugin would otherwise have deleted the file, the settings screen lists it. Kept files are deleted when you delete the photo from the Media Library.

If you use Elementor, its generated files are cleared, so its background images use the new address.

If you stamp a photo of your own that other people use in their posts, the address is updated there too.

On a multisite network, only the site that the photo belongs to is updated. Before an old file is deleted, the posts of the other sites are searched for it too, and on a network with more than 100 sites it is always kept.

= What happens to the old files? =

"Update watermark" and "Remove watermark" write new files. The old ones, which carry the earlier mark, stay on the server for a week, because cached pages, feed readers and e-mails can still show them. Then they are deleted, unless something on your site still uses them.

The plugin empties the page cache of WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache, WP Fastest Cache, Cache Enabler, WP-Optimize, Breeze, Hummingbird and SiteGround Optimizer about half a minute after a change. If you use another cache or a CDN that stores whole pages, empty it yourself, above all after "Add watermark" with "Delete the unwatermarked files" on: those files are deleted at once. The image sitemap of an SEO plugin can name an old file until you next save the post.

= A post that uses the photo is open in the editor. What happens? =

The plugin changes nothing and tells you which post it is. Close the post and try again.

= What if I replace or retouch a photo that has a watermark? =

The plugin notices that the file is no longer the one it wrote, and never makes the photo again from its clean copy without asking you: that would undo your work, and a face or a number plate that you blurred could be seen again. It compares the pictures to tell you what it looks like, but it can miss a small edit, so the answer is yours.

* If you put another picture in its place, for example with Enable Media Replace, open the image and use "Add watermark" to stamp the new one.
* If you retouched the watermarked photo and want another watermark or none, retouch your own original instead and upload it as a new photo.

= I use an image optimiser. What happens to its files? =

An optimiser that works while you upload makes no difference. One that works later, in the background, changes the files after they were stamped, so the plugin asks before it updates or removes the watermark. In a bulk run it asks once at the end, for all of these photos together.

Extra copies that an optimiser puts next to a photo, such as photo.jpg.webp, photo-jpg.webp or photo.avif, are deleted together with the photo's old files, unless something on your site uses them.

= What happens when I uninstall the plugin? =

Its settings are deleted. Your photos stay as they are. The clean copies and the record of which photos were stamped stay too, so you can still change or remove the watermark if you install the plugin again. If you will not, and you have the originals yourself, you can delete the folder stamp-my-photos inside your uploads folder to free the space.

= What does the server need? =

The GD extension, which draws the mark. The plugin uses Imagick for the photo when WordPress does. A very large photo needs a lot of memory with GD: about 250 MB for 50 megapixels, and about 450 MB when the photo is a WebP or has to be turned upright, as many portrait phone photos do. If there is not enough, the photo is uploaded without the mark and the settings screen lists the problem. If the server stops the upload while the mark is being drawn, the unmarked file stays at its address for ten minutes or more. It is deleted the next time someone opens the dashboard after that, or by WordPress's daily clean-up. Then you can upload the photo again.

= Are there hooks for developers? =

* `stamp_my_photos_stamp_upload` (bool, $upload, $context): whether to stamp this upload. The value is false for a WooCommerce downloadable file.
* `stamp_my_photos_engine` (string, $mime): 'gd' or 'imagick'.
* `stamp_my_photos_max_pixels` (int): the largest photo to try, 120 million pixels by default.
* `stamp_my_photos_known_markers` (string[]): texts that mean a file is watermarked already. They are looked for at the start of a JPEG comment, and anywhere in the XMP or EXIF data of a WebP.
* `stamp_my_photos_hosts` (string[]): host names, in lower case and without a port, whose image addresses are updated in posts. Add the site's earlier address or an image CDN if posts use it. The path must be the same as on your site, for example /wp-content/uploads/2026/12/photo.jpg.
* `stamp_my_photos_searched_tables` (string[]): tables of other plugins in which an old file's name is looked for before the file is deleted. Tables that only list files, such as those of image optimisers, are left out already.
* `stamp_my_photos_keep_old_files` (int): for how many seconds the files with an earlier mark stay after "Update watermark" or "Remove watermark". A week by default, 0 to delete them at once.
* `stamp_my_photos_added` ($attachment_id, $counts, $again): after a photo was stamped from the Media Library. $again is true for "Update watermark".
* `stamp_my_photos_removed` ($attachment_id, $counts): after a mark was taken off.
* `stamp_my_photos_urls_changed`: after image addresses changed in posts.

== Screenshots ==

1. The settings screen, with a live preview.
2. Stamping photos from the Media Library.

== Changelog ==

= 1.0.0 =
* First release.

== Credits ==

* Roboto Slab by Christian Robertson, Apache License 2.0 (assets/fonts/RobotoSlab-LICENSE.txt). ExtraBold, made from the variable font at https://github.com/google/fonts.
* Fira Code by the Fira Code Project Authors, SIL Open Font License 1.1 (assets/fonts/FiraCode-OFL.txt). Medium and SemiBold, made from the variable font at https://github.com/google/fonts.
