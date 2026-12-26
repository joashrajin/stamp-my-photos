# Stamp My Photos

![Stamp My Photos](.wordpress-org/banner-1544x500.png)

A WordPress plugin that puts your own logo or text on your photos, on every new upload or on photos already in the Media Library. It keeps a clean copy, so you can change the mark or take it off later.

- Text with a logo, logo only, a label with the year, or a film-camera date stamp
- Picks light or dark text from the corner of each photo
- Keeps camera data, and the colour profile of RGB photos
- Needs GD (no FreeType), and uses Imagick for the photo when WordPress does
- Leaves imported images, photos sent in by visitors and WooCommerce downloadable files alone (the first two can be switched on)
- Moves the clean files of photos you stamp later to a private folder, so the old addresses stop showing them
- Keeps an old file that something on the site still uses, and lists it on the settings screen
- Stamps nothing until you have set up your own mark

Requires WordPress 6.9 and PHP 7.4 or later. [readme.txt](readme.txt) has the full description, the FAQ and the developer hooks.

![The settings screen with a live preview](.wordpress-org/screenshot-1.png)

## Install

Download the zip from the releases page, upload it under Plugins > Add New > Upload Plugin, and activate it. The setup screen opens.

## Licence

GPL-2.0-or-later. The bundled fonts have their own licences in [assets/fonts](assets/fonts).
