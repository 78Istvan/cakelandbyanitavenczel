<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

class ApiException extends RuntimeException
{
    private $httpStatus;

    public function __construct(string $message, int $httpStatus = 400)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}

function read_json_file(string $path, array $default): array
{
    if (!is_file($path)) {
        return $default;
    }

    $contents = file_get_contents($path);
    $decoded = $contents === false ? null : json_decode($contents, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('A saved image data file could not be read. Check its JSON format.');
    }
    return $decoded;
}

function write_json_file(string $path, array $data, int $permissions = 0644): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Image data could not be encoded as JSON.');
    }

    $temporaryPath = tempnam(__DIR__, '.image-data-');
    if ($temporaryPath === false) {
        throw new RuntimeException('Unable to create a temporary image data file.');
    }

    $written = file_put_contents($temporaryPath, $json . PHP_EOL, LOCK_EX);
    if ($written === false || !chmod($temporaryPath, $permissions) || !rename($temporaryPath, $path)) {
        if (is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
        throw new RuntimeException('Unable to save image data. Check write permissions for the website folder.');
    }
}

function read_uploads(): array
{
    $uploads = read_json_file(__DIR__ . '/uploads.json', []);
    foreach ($uploads as $upload) {
        if (!is_array($upload) || empty($upload['public_id']) || empty($upload['url'])) {
            throw new RuntimeException('The saved upload list contains invalid data.');
        }
    }
    return array_values($uploads);
}

function local_images(): array
{
    $galleryPaths = glob(__DIR__ . '/assets/gallery-*');
    $heroPaths = glob(__DIR__ . '/assets/hero-*');
    if ($galleryPaths === false || $heroPaths === false) {
        throw new RuntimeException('Unable to read the assets folder.');
    }
    $paths = array_merge($galleryPaths, $heroPaths);
    sort($paths, SORT_STRING);

    $images = [];
    foreach ($paths as $path) {
        if (!is_file($path) || !preg_match('/\.(?:jpe?g|png|webp)$/i', $path)) {
            continue;
        }

        $filename = basename($path);
        $label = preg_replace('/[-_]+/', ' ', pathinfo($filename, PATHINFO_FILENAME));
        $images[] = [
            'id' => 'local:assets/' . $filename,
            'url' => 'assets/' . rawurlencode($filename),
            'alt' => ucfirst((string) $label),
            'source' => 'local',
        ];
    }
    return $images;
}

function image_registry(array $uploads): array
{
    $images = local_images();
    foreach ($uploads as $upload) {
        $images[] = [
            'id' => (string) $upload['public_id'],
            'url' => (string) $upload['url'],
            'alt' => (string) ($upload['alt'] ?? ''),
            'source' => 'cloudinary',
        ];
    }
    return $images;
}

function current_site_data(): array
{
    $data = read_json_file(__DIR__ . '/data.json', []);
    if (
        !isset($data['hero']['url'], $data['gallery'])
        || !is_string($data['hero']['url'])
        || !is_array($data['gallery'])
    ) {
        throw new RuntimeException('data.json must contain a hero image and a gallery list.');
    }
    return $data;
}

function cloudinary_config(): array
{
    $config = app_config();
    $cloudName = (string) $config['CLOUDINARY_CLOUD_NAME'];
    $apiKey = (string) $config['CLOUDINARY_API_KEY'];
    $apiSecret = (string) $config['CLOUDINARY_API_SECRET'];

    if ($cloudName === '' || $apiKey === '' || $apiSecret === '') {
        throw new ApiException('Set CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY, and CLOUDINARY_API_SECRET in .env first.', 503);
    }
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $cloudName)) {
        throw new RuntimeException('CLOUDINARY_CLOUD_NAME has an invalid format.');
    }

    return [$cloudName, $apiKey, $apiSecret];
}

function cloudinary_signature(array $parameters, string $apiSecret): string
{
    ksort($parameters, SORT_STRING);
    $parts = [];
    foreach ($parameters as $key => $value) {
        if ($value !== '' && $value !== null) {
            $parts[] = $key . '=' . $value;
        }
    }
    return sha1(implode('&', $parts) . $apiSecret);
}

function cloudinary_post(string $url, array $fields): array
{
    if (!function_exists('curl_init')) {
        throw new ApiException('PHP cURL is not enabled on this hosting account.', 503);
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to start a Cloudinary request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 90,
    ]);
    $body = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($body === false) {
        error_log('Cloudinary request failed: ' . $curlError);
        throw new ApiException('Could not connect to Cloudinary. Please try again.', 502);
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        error_log('Cloudinary returned an invalid response (HTTP ' . $httpStatus . ').');
        throw new ApiException('Cloudinary returned an invalid response.', 502);
    }
    if ($httpStatus < 200 || $httpStatus >= 300 || isset($decoded['error'])) {
        $message = isset($decoded['error']['message']) && is_string($decoded['error']['message'])
            ? $decoded['error']['message']
            : 'Cloudinary could not complete the request.';
        error_log('Cloudinary API error (HTTP ' . $httpStatus . '): ' . $message);
        throw new ApiException($message, 502);
    }

    return $decoded;
}

function require_admin_and_csrf(): void
{
    if (!is_admin()) {
        throw new ApiException('Please sign in again to continue.', 401);
    }
    if (!valid_csrf_token($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        throw new ApiException('Your session token expired. Refresh the page and try again.', 403);
    }
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'images') {
        if (!is_admin()) {
            throw new ApiException('Please sign in to manage images.', 401);
        }

        $uploads = read_uploads();
        $data = current_site_data();
        $images = image_registry($uploads);
        $idsByUrl = [];
        $altByUrl = [$data['hero']['url'] => (string) ($data['hero']['alt'] ?? '')];
        foreach ($data['gallery'] as $galleryImage) {
            if (isset($galleryImage['url'])) {
                $altByUrl[$galleryImage['url']] = (string) ($galleryImage['alt'] ?? '');
            }
        }
        foreach ($images as $index => $image) {
            $idsByUrl[$image['url']] = $image['id'];
            if (isset($altByUrl[$image['url']])) {
                $images[$index]['alt'] = $altByUrl[$image['url']];
            }
        }

        $heroId = $idsByUrl[$data['hero']['url']] ?? '';
        $galleryIds = [];
        foreach ($data['gallery'] as $galleryImage) {
            if (isset($galleryImage['url'], $idsByUrl[$galleryImage['url']])) {
                $galleryIds[] = $idsByUrl[$galleryImage['url']];
            }
        }

        json_response([
            'images' => $images,
            'active' => ['heroId' => $heroId, 'galleryIds' => $galleryIds],
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new ApiException('Unsupported request method.', 405);
    }
    require_admin_and_csrf();

    $action = (string) ($_GET['action'] ?? '');
    if ($action === 'upload') {
        if (!isset($_FILES['photo']) || !is_array($_FILES['photo'])) {
            throw new ApiException('Choose an image to upload.');
        }

        $file = $_FILES['photo'];
        $temporaryFile = $file['tmp_name'] ?? null;
        $originalName = $file['name'] ?? null;
        $fileSize = $file['size'] ?? null;
        if (
            ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($temporaryFile)
            || !is_string($originalName)
            || !is_numeric($fileSize)
            || !is_uploaded_file($temporaryFile)
        ) {
            throw new ApiException('The image upload did not complete. Please choose the file again.');
        }
        if ((int) $fileSize > 10 * 1024 * 1024) {
            throw new ApiException('Each image must be 10 MB or smaller.', 413);
        }

        if (!class_exists('finfo')) {
            throw new ApiException('The PHP Fileinfo extension is not enabled on this hosting account.', 503);
        }
        if (!function_exists('curl_init') || !class_exists('CURLFile')) {
            throw new ApiException('PHP cURL is not enabled on this hosting account.', 503);
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($temporaryFile);
        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mimeType, $allowedTypes, true)) {
            throw new ApiException('Use a JPG, PNG, or WebP image.');
        }

        [$cloudName, $apiKey, $apiSecret] = cloudinary_config();
        $timestamp = time();
        $publicId = 'cakeland_' . bin2hex(random_bytes(12));
        $parameters = [
            'folder' => 'cakeland-seasonal',
            'public_id' => $publicId,
            'timestamp' => $timestamp,
        ];
        $signature = cloudinary_signature($parameters, $apiSecret);
        $cloudinaryResponse = cloudinary_post(
            'https://api.cloudinary.com/v1_1/' . rawurlencode($cloudName) . '/image/upload',
            $parameters + [
                'api_key' => $apiKey,
                'signature' => $signature,
                'file' => new CURLFile($temporaryFile, $mimeType, basename($originalName)),
            ]
        );

        if (empty($cloudinaryResponse['public_id']) || empty($cloudinaryResponse['secure_url'])) {
            throw new ApiException('Cloudinary uploaded the image but returned incomplete image details.', 502);
        }
        $submittedAlt = $_POST['alt'] ?? '';
        $alt = is_string($submittedAlt) ? trim(strip_tags($submittedAlt)) : '';
        if ($alt === '') {
            $alt = ucfirst((string) preg_replace('/[-_]+/', ' ', pathinfo($originalName, PATHINFO_FILENAME)));
        }
        $upload = [
            'public_id' => (string) $cloudinaryResponse['public_id'],
            'url' => (string) $cloudinaryResponse['secure_url'],
            'alt' => substr($alt, 0, 500),
        ];
        $uploads = read_uploads();
        $uploads[] = $upload;
        write_json_file(__DIR__ . '/uploads.json', $uploads, 0600);

        json_response(['ok' => true, 'image' => [
            'id' => $upload['public_id'],
            'url' => $upload['url'],
            'alt' => $upload['alt'],
            'source' => 'cloudinary',
        ]], 201);
    }

    if ($action === 'save') {
        $payload = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            throw new ApiException('The image selection could not be read.');
        }

        $heroId = $payload['hero_id'] ?? '';
        $galleryIds = $payload['gallery_ids'] ?? null;
        $altById = $payload['alt_by_id'] ?? [];
        if (!is_string($heroId) || !is_array($galleryIds) || count($galleryIds) !== 10 || !is_array($altById)) {
            throw new ApiException('Choose one hero image and exactly 10 gallery images.');
        }
        foreach ($galleryIds as $imageId) {
            if (!is_string($imageId)) {
                throw new ApiException('Choose 10 different images for the gallery.');
            }
        }
        if (count(array_unique($galleryIds)) !== 10) {
            throw new ApiException('Choose 10 different images for the gallery.');
        }

        $uploads = read_uploads();
        $images = image_registry($uploads);
        $imagesById = [];
        foreach ($images as $image) {
            $imagesById[$image['id']] = $image;
        }
        if (!isset($imagesById[$heroId])) {
            throw new ApiException('The selected hero image is no longer available. Refresh and choose again.');
        }

        $gallery = [];
        foreach ($galleryIds as $imageId) {
            if (!is_string($imageId) || !isset($imagesById[$imageId])) {
                throw new ApiException('A selected gallery image is no longer available. Refresh and choose again.');
            }
            $image = $imagesById[$imageId];
            $alt = isset($altById[$imageId]) && is_string($altById[$imageId])
                ? trim(strip_tags($altById[$imageId]))
                : $image['alt'];
            $gallery[] = ['url' => $image['url'], 'alt' => substr($alt, 0, 500)];
        }

        $heroImage = $imagesById[$heroId];
        $heroAlt = isset($altById[$heroId]) && is_string($altById[$heroId])
            ? trim(strip_tags($altById[$heroId]))
            : $heroImage['alt'];
        $data = [
            'hero' => ['url' => $heroImage['url'], 'alt' => substr($heroAlt, 0, 500)],
            'gallery' => $gallery,
        ];
        write_json_file(__DIR__ . '/data.json', $data);

        foreach ($uploads as &$upload) {
            if (isset($altById[$upload['public_id']]) && is_string($altById[$upload['public_id']])) {
                $upload['alt'] = substr(trim(strip_tags($altById[$upload['public_id']])), 0, 500);
            }
        }
        unset($upload);
        write_json_file(__DIR__ . '/uploads.json', $uploads, 0600);

        json_response(['ok' => true]);
    }

    if ($action === 'delete') {
        $payload = json_decode((string) file_get_contents('php://input'), true);
        $publicId = is_array($payload) ? ($payload['public_id'] ?? '') : '';
        if (!is_string($publicId) || $publicId === '') {
            throw new ApiException('Choose an uploaded image to delete.');
        }

        $uploads = read_uploads();
        $target = null;
        foreach ($uploads as $upload) {
            if ($upload['public_id'] === $publicId) {
                $target = $upload;
                break;
            }
        }
        if ($target === null) {
            throw new ApiException('That uploaded image was not found. Refresh the page and try again.', 404);
        }

        $data = current_site_data();
        $activeUrls = array_column($data['gallery'], 'url');
        if ($data['hero']['url'] === $target['url'] || in_array($target['url'], $activeUrls, true)) {
            throw new ApiException('Replace this image in the active hero or gallery before deleting it.');
        }

        [$cloudName, $apiKey, $apiSecret] = cloudinary_config();
        $timestamp = time();
        $parameters = ['public_id' => $publicId, 'timestamp' => $timestamp];
        $signature = cloudinary_signature($parameters, $apiSecret);
        $cloudinaryResponse = cloudinary_post(
            'https://api.cloudinary.com/v1_1/' . rawurlencode($cloudName) . '/image/destroy',
            $parameters + ['api_key' => $apiKey, 'signature' => $signature]
        );
        if (!in_array($cloudinaryResponse['result'] ?? '', ['ok', 'not found'], true)) {
            throw new ApiException('Cloudinary did not confirm image deletion.', 502);
        }

        $uploads = array_values(array_filter($uploads, static function ($upload) use ($publicId): bool {
            return $upload['public_id'] !== $publicId;
        }));
        write_json_file(__DIR__ . '/uploads.json', $uploads, 0600);
        json_response(['ok' => true]);
    }

    throw new ApiException('Unknown image manager action.', 404);
} catch (ApiException $error) {
    json_response(['error' => $error->getMessage()], $error->httpStatus());
} catch (Throwable $error) {
    error_log('Image manager API error: ' . $error->getMessage());
    json_response(['error' => 'The image manager encountered an error. Check server configuration and file permissions.'], 500);
}
