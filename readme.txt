=== Stamp My Photos ===
Contributors: joashrajin
Tags: watermark, photos, images, logo, media library
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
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

The clean files are kept, and "Remove watermark" puts them back. A week after you stamp a photo they move to the private folder, so nobody can open the photo without its mark at the old address. A file that something else on your site still uses stays, and the settings screen lists it. The plugin writes the stamped photo under a new file name, so browsers and image CDNs do not keep showing the old one, and updates the posts and pages that use it.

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

No. They are in the folder stamp-my-photos inside your uploads folder. Their names there are random and appear nowhere on your site, and Apache servers refuse to open the folder.

A new upload is there from the start. When you stamp a photo that was already in the Media Library, its clean files stay at their old addresses for a week, because cached pages, feed readers and e-mails can still show them. Then they move to the private folder, and the old addresses stop working, also in e-mails you have sent and on other sites that show the photo. If you do not want to wait, use the button under Existing images in the settings.

This covers every file that WordPress keeps for the photo: all sizes, the full-size upload, the HEIC that a phone photo was made from, and the version from before a crop. JPEG and WebP sizes that an earlier theme or setting left behind are recognised by their name and by what they show.

Some copies are out of the plugin's reach:

* A clean file that something on your site still uses, such as a widget, a custom field or a file of your theme, stays at its old address, and the settings screen lists it. Change it there, then use the button again.
* Files of other plugins are not searched, and neither is code that puts an address together from parts or that a page builder stores encoded, such as the Raw HTML element of WPBakery. If one of them shows a photo by its address, put the new address there.
* Two Media Library entries with the same file, as some translation plugins make them, keep the clean files at their old addresses if both are stamped.
* Search engines, image CDNs and visitors' browsers can hold copies for a while.
* A plugin that makes its own copies of your photos, as some gallery plugins do, keeps its copies.
* If you restore the uploads folder from a backup that was made before the move, the clean files are back at their old addresses. Restore the database from the same backup too: then the button moves them again.

If you switch on "Delete the unwatermarked files", they are deleted at once instead. The watermark can then no longer be changed or removed. A file that something still uses stays at its old address until you delete the photo from the Media Library, and the button does not move it. Smaller copies from an earlier theme or size setting, which WordPress no longer lists, stay as well.

= I stamped photos with version 1.0.0. Are their clean files private? =

Not yet. That version left them at their old addresses. Open Settings > Stamp My Photos: under Existing images it says how many photos this is about, with a button that moves the files.

= Why does a cropped thumbnail not show the mark? =

Square thumbnails cut off the edges of a photo, and the mark sits near an edge. The full photo and every uncropped size carry it.

= Which places are updated when I stamp an existing photo? =

Posts, pages, synced patterns and templates, and their revisions. Image addresses in excerpts, widgets, custom fields, page builders and other plugins' settings keep pointing to the old file, so that file stays on the server, also when you update or remove a watermark. Sliders and other plugins that keep their content in tables of their own are checked too, and so are the files of your theme. If the plugin would otherwise have moved or deleted the file, the settings screen lists it. Kept files are deleted when you delete the photo from the Media Library. Only sizes that WordPress no longer lists stay then, if something still uses them, and the settings screen names them under the recent problems.

If you use Elementor, its generated files are cleared, so its background images use the new address.

If you stamp a photo of your own that other people use in their posts, the address is updated there too.

On a multisite network, only the site that the photo belongs to is updated. Before an old file is moved or deleted, the posts of the other sites are searched for it too, and on a network with more than 100 sites it always stays.

= What happens to the old files? =

After "Update watermark" and "Remove watermark" the photo has other files. Those with the earlier mark stay on the server for a week, because cached pages, feed readers and e-mails can still show them. Then they are deleted, unless something on your site still uses them. The clean files stay for a week after "Add watermark" for the same reason, and then move to the private folder.

"Remove watermark" puts the clean files back under their old names. If another photo has one of these names by then, the clean photo gets a new name. So does a photo that was stamped on upload.

The plugin empties the page cache of WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache, WP Fastest Cache, Cache Enabler, WP-Optimize, Breeze, Hummingbird and SiteGround Optimizer about half a minute after a change. If you use another cache or a CDN that stores whole pages, empty it yourself, above all after "Add watermark" with "Delete the unwatermarked files" on: those files are deleted at once. The image sitemap of an SEO plugin can name an old file until you next save the post.

= A post that uses the photo is open in the editor. What happens? =

The plugin changes nothing and tells you which post it is. Close the post and try again.

= What if I replace or retouch a photo that has a watermark? =

The plugin notices that the file is no longer the one it wrote, and never makes the photo again from its clean copy without asking you: that would undo your work, and a face or a number plate that you blurred could be seen again. It compares the pictures to tell you what it looks like, but it can miss a small edit, so the answer is yours.

* If you put another picture in its place, for example with Enable Media Replace, open the image and use "Add watermark" to stamp the new one.
* If you retouched the watermarked photo and want another watermark or none, retouch your own original instead and upload it as a new photo.

= I use an image optimiser. What happens to its files? =

An optimiser that works while you upload makes no difference. One that works later, in the background, changes the files after they were stamped, so the plugin asks before it updates or removes the watermark. In a bulk run it asks once at the end, for all of these photos together.

Extra copies that an optimiser puts next to a photo, such as photo.jpg.webp, photo-jpg.webp or photo.avif, are deleted when the photo's old files are moved or deleted, unless something on your site uses them.

= What happens when I uninstall the plugin? =

Its settings are deleted. Your photos stay as they are. The private folder and the record of which photos were stamped stay too, so you can still change or remove the watermark if you install the plugin again.

Clean files that have not moved to the private folder yet stay at their old, public addresses. So before you deactivate or uninstall the plugin, use the button under Existing images in the settings.

If you will not install it again, and you have the originals yourself, you can delete the folder stamp-my-photos inside your uploads folder to free the space.

= What does the server need? =

The GD extension, which draws the mark. The plugin uses Imagick for the photo when WordPress does. A very large photo needs a lot of memory with GD: about 250 MB for 50 megapixels, and about 450 MB when the photo is a WebP or has to be turned upright, as many portrait phone photos do. If there is not enough, the photo is uploaded without the mark and the settings screen lists the problem. If the server stops the upload while the mark is being drawn, the unmarked file stays at its address for ten minutes or more. It is deleted the next time someone opens the dashboard after that, or by WordPress's daily clean-up. Then you can upload the photo again.

= Are there hooks for developers? =

* `stamp_my_photos_stamp_upload` (bool, $upload, $context): whether to stamp this upload. The value is false for a WooCommerce downloadable file.
* `stamp_my_photos_engine` (string, $mime): 'gd' or 'imagick'.
* `stamp_my_photos_max_pixels` (int): the largest photo to try, 120 million pixels by default.
* `stamp_my_photos_known_markers` (string[]): texts that mean a file is watermarked already. They are looked for at the start of a JPEG comment, and anywhere in the XMP or EXIF data of a WebP.
* `stamp_my_photos_hosts` (string[]): host names, in lower case and without a port, whose image addresses are updated in posts. Add the site's earlier address or an image CDN if posts use it. The path must be the same as on your site, for example /wp-content/uploads/2026/12/photo.jpg.
* `stamp_my_photos_searched_tables` (string[]): tables of other plugins in which an old file's name is looked for before the file is deleted. Tables that only list files, such as those of image optimisers, are left out already.
* `stamp_my_photos_keep_old_files` (int): for how many seconds old files stay at their address after a change. After "Add watermark" these are the clean files, which then move to the private folder. After "Update watermark" or "Remove watermark" they are the files with the earlier mark, which are then deleted. A week by default, 0 to move or delete them at once.
* `stamp_my_photos_added` ($attachment_id, $counts, $again): after a photo was stamped from the Media Library. $again is true for "Update watermark".
* `stamp_my_photos_removed` ($attachment_id, $counts): after a mark was taken off.
* `stamp_my_photos_urls_changed`: after image addresses changed in posts.

== Screenshots ==

1. The settings screen, with a live preview.
2. Stamping photos from the Media Library.

== Changelog ==

= 1.0.1 =
* The clean files of photos that you stamp from the Media Library no longer stay at their old addresses. After a week they move to the private folder, and "Remove watermark" puts them back.
* A button in the settings does the same at once, also for photos stamped with version 1.0.0. It lists the files that something still uses.
* The HEIC original of a phone photo, the untouched upload of a photo that WordPress turned upright, and sizes that WordPress no longer lists are moved too. Version 1.0.0 did not know about them.
* A photo that a file of your theme shows is recognised as in use.
* Photos with special letters in their file name, such as "Tom & Ann (1).jpg", are found in posts in the usual ways WordPress writes them.
* If the server stopped in the middle of "Add watermark" and you cropped the photo after that, "Remove watermark" also puts the posts back.
* Comments that are not approved no longer count as a use of a photo.

= 1.0.0 =
* First release.

== Credits ==

* Roboto Slab by Christian Robertson, Apache License 2.0 (assets/fonts/RobotoSlab-LICENSE.txt). ExtraBold, made from the variable font at https://github.com/google/fonts.
* Fira Code by the Fira Code Project Authors, SIL Open Font License 1.1 (assets/fonts/FiraCode-OFL.txt). Medium and SemiBold, made from the variable font at https://github.com/google/fonts.
