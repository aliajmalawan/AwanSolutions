<?php
namespace App\Services;

use App\Models\Setting;

/**
 * Company logo. Uploads are validated by content (not the client's claimed type), decoded and RE-ENCODED to a small PNG with GD,
 * which strips metadata and anything that is not pixel data. SVG is refused on purpose (it can carry scripts).
 */
class BrandingService
{
    public const MAX_BYTES = 1048576;      // 1 MB upload
    private const MAX_SIDE = 4000;         // refuse absurd dimensions (decompression bombs)
    private const OUT_HEIGHT = 128;        // stored size: plenty for the sidebar and login page

    public static function dir(): string
    {
        $d = __DIR__ . '/../../storage/branding';
        if (!is_dir($d)) @mkdir($d, 0775, true);
        return $d;
    }

    /** Absolute path of the current logo, or null. The stored name is re-validated, never trusted. */
    public static function path(): ?string
    {
        $n = Setting::get('company_logo');
        if (!preg_match('/^logo-[a-f0-9]{16}\.png$/', $n)) return null;
        $p = self::dir() . '/' . $n;
        return is_file($p) ? $p : null;
    }

    /** @param array $file one entry of $_FILES @return string stored file name @throws \RuntimeException with a user-facing message */
    public static function store(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(match ($file['error'] ?? 0) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The logo is too large (max 1 MB).',
                default => 'The logo could not be uploaded. Please try again.',
            });
        }
        $tmp = (string)$file['tmp_name'];
        if (!is_uploaded_file($tmp)) throw new \RuntimeException('Invalid upload.');
        if (filesize($tmp) > self::MAX_BYTES) throw new \RuntimeException('The logo is too large (max 1 MB).');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) throw new \RuntimeException('The logo must be a PNG, JPG, WebP or GIF image.');
        $info = @getimagesize($tmp);
        if (!$info || $info[0] < 16 || $info[1] < 16 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) throw new \RuntimeException('The logo must be an image between 16 and ' . self::MAX_SIDE . ' pixels.');
        if (!function_exists('imagecreatefromstring')) throw new \RuntimeException('Image processing (GD) is not available on this server.');
        $src = @imagecreatefromstring((string)file_get_contents($tmp));
        if (!$src) throw new \RuntimeException('The image could not be read.');

        $h = min(self::OUT_HEIGHT, $info[1]); $w = max(1, (int)round($info[0] * $h / $info[1]));
        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false); imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);

        $name = 'logo-' . bin2hex(random_bytes(8)) . '.png';
        if (!imagepng($dst, self::dir() . '/' . $name)) throw new \RuntimeException('The logo could not be saved.');
        self::remove(false);
        Setting::set(['company_logo' => $name]);
        return $name;
    }

    public static function remove(bool $clearSetting = true): void
    {
        if ($p = self::path()) @unlink($p);
        if ($clearSetting) Setting::set(['company_logo' => '']);
    }

    /** URL for <img>; the version changes with every upload so browsers never show a stale logo. */
    public static function url(): ?string
    {
        return self::path() ? url('/branding/logo') . '?v=' . substr(Setting::get('company_logo'), 5, 8) : null;
    }
}
