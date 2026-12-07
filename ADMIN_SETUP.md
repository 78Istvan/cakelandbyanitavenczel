# Cakeland image manager setup

## cPanel deployment

1. Upload `admin.php`, `api.php`, `bootstrap.php`, `config.php`, `data.json`, and `.htaccess` beside `index.html`. Keep the existing `assets/` folder in place.
2. In cPanel File Manager, copy `.env.example` to `.env` and fill in the values. Set `.env` permissions to `600` if the File Manager allows it:
   - `ADMIN_PASSWORD`: a long, unique password.
   - `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, and `CLOUDINARY_API_SECRET`: values from the Cloudinary dashboard.
3. Use HTTPS for the website and sign in at `/admin.php`. The page is intentionally not linked from the public site.
4. Ensure the account's PHP process can write `data.json` and create/update `uploads.json` in the website folder. Do not make the folder world-writable.

The host needs PHP 7.3 or later with the cURL, Fileinfo, and session extensions enabled. Set PHP's `upload_max_filesize` to at least `10M` and `post_max_size` slightly higher (for example `12M`). Uploads are sent one at a time and are limited to 10 MB each.

## Managing images

Upload one or more JPG, PNG, or WebP files. Select one hero image and assign all 10 gallery positions, then save. This keeps the existing two-row gallery layout and lets you replace a specific position. To delete a Cloudinary upload currently in use, first save a replacement; then delete the old upload.

`data.json` intentionally contains only the active image URLs and alt text and is fetched by the public page. `.env`, `config.php`, `bootstrap.php`, `uploads.json`, and temporary image-data files are blocked from direct browser access by `.htaccess`. Keep `.env` and Cloudinary credentials private; never commit them.
