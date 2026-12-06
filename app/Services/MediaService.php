<?php
namespace App\Services;

use App\Models\Channel;
use RuntimeException;

/**
 * Media handling for both directions.
 *  - Files live in storage/media (outside the web root, with a deny-all .htaccess as a second layer) under RANDOM names;
 *    the customer-supplied name is only kept as display metadata (message_media.file_name), sanitised.
 *  - Every file is validated by CONTENT (finfo), not by the client's claim: supported type, matching kind, size limit.
 *  - Files are only ever served through ChatController::media() (login + conversation scope required).
 */
class MediaService
{
    /** mime => [kind, extension, human label, safe to show inline in the browser] */
    public const TYPES = [
        'image/jpeg' => ['image', 'jpg', 'JPEG image', true],
        'image/png' => ['image', 'png', 'PNG image', true],
        'image/webp' => ['sticker', 'webp', 'WebP sticker', true],           // inbound stickers
        'video/mp4' => ['video', 'mp4', 'MP4 video', true],
        'video/3gpp' => ['video', '3gp', '3GP video', false],
        'audio/mpeg' => ['audio', 'mp3', 'MP3 audio', true],
        'audio/ogg' => ['audio', 'ogg', 'OGG audio', true],                  // WhatsApp voice notes are audio/ogg (opus)
        'audio/aac' => ['audio', 'aac', 'AAC audio', true],
        'audio/mp4' => ['audio', 'm4a', 'M4A audio', true],
        'audio/amr' => ['audio', 'amr', 'AMR audio', false],
        'application/pdf' => ['document', 'pdf', 'PDF document', true],
        'text/plain' => ['document', 'txt', 'Text file', false],
        'application/msword' => ['document', 'doc', 'Word document', false],
        'application/vnd.ms-excel' => ['document', 'xls', 'Excel spreadsheet', false],
        'application/vnd.ms-powerpoint' => ['document', 'ppt', 'PowerPoint', false],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', 'docx', 'Word document', false],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['document', 'xlsx', 'Excel spreadsheet', false],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['document', 'pptx', 'PowerPoint', false],
    ];
    /** WhatsApp Cloud API size limits (MB) per kind. */
    private const LIMITS_MB = ['image' => 5, 'sticker' => 1, 'audio' => 16, 'video' => 16, 'document' => 100];
    /** What finfo reports for files that are really something more specific, decided by extension / container. */
    private const GENERIC = ['application/octet-stream', 'application/zip', 'application/x-zip-compressed', 'application/CDF', 'application/x-ole-storage',
        'application/vnd.ms-office', 'application/CDFV2', 'application/CDFV2-encrypted', 'application/x-empty', 'text/plain'];
    private const OOXML = ['docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'word/'],
                           'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xl/'],
                           'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'ppt/']];
    private const OLE = ['doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint'];

    public static function root(): string
    {
        $dir = __DIR__ . '/../../storage/media';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        self::protect($dir);
        return realpath($dir) ?: $dir;
    }

    /** Second layer behind "storage is outside the web root": Apache must never serve or execute anything here. */
    private static function protect(string $dir): void
    {
        $f = $dir . '/.htaccess';
        if (is_file($f)) return;
        @file_put_contents($f, "# Private storage: never served directly, never executed.\nRequire all denied\n"
            . "<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n<IfModule mod_php7.c>\n  php_flag engine off\n</IfModule>\n<IfModule mod_php8.c>\n  php_flag engine off\n</IfModule>\n"
            . "RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\nOptions -ExecCGI -Indexes\n");
    }

    // ---- type / size rules ------------------------------------------------------
    /** @return array{0:string,1:string,2:string,3:bool}|null [kind, ext, label, inline] */
    public static function info(?string $mime): ?array
    {
        return self::TYPES[strtolower(trim(explode(';', (string)$mime)[0]))] ?? null;
    }

    public static function limitBytes(string $kind): int
    {
        $cfg = (require __DIR__ . '/../../config/whatsapp.php')['media_limits_mb'] ?? [];
        $cap = $cfg[$kind] ?? self::LIMITS_MB[$kind] ?? 16;
        $set = (int)\App\Models\Setting::get('upload_limit_' . $kind);   // System Settings: may lower the limit, never exceed WhatsApp's maximum
        return (int)(($set > 0 ? min($set, $cap) : $cap) * 1024 * 1024);
    }

    /** Display filename: no path, no control/odd characters, extension forced to match the real type. */
    public static function safeName(?string $name, string $mime = ''): string
    {
        $name = basename(str_replace('\\', '/', (string)$name));
        $name = preg_replace('/[^\p{L}\p{N} ._()\-]/u', '_', $name);
        $name = trim(preg_replace('/\.{2,}/', '.', $name), " ._");
        $ext = self::info($mime)[1] ?? null;
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = mb_substr($base !== '' ? $base : 'file', 0, 80);
        return $base . ($ext ? '.' . $ext : ((($e = strtolower(pathinfo($name, PATHINFO_EXTENSION))) && preg_match('/^[a-z0-9]{1,5}$/', $e)) ? '.' . $e : ''));
    }

    /**
     * Decide the true MIME type from the file CONTENT (plus extension only to tell apart containers like docx/xlsx/doc/xls).
     * @return string|null a supported MIME type, or null when the content is not an allowed type
     */
    public static function detect(string $path, ?string $filename = null, ?string $declared = null): ?string
    {
        $f = new \finfo(FILEINFO_MIME_TYPE);
        $sniff = (string)$f->file($path);
        $ext = strtolower(pathinfo((string)$filename, PATHINFO_EXTENSION));
        $declared = $declared ? strtolower(trim(explode(';', $declared)[0])) : null;
        $sniff = match ($sniff) {
            'video/ogg', 'application/ogg', 'audio/x-opus+ogg', 'audio/opus' => 'audio/ogg',
            'audio/x-m4a', 'audio/m4a' => 'audio/mp4', 'audio/x-hx-aac-adts' => 'audio/aac', 'audio/mp3' => 'audio/mpeg', 'audio/x-wav' => 'audio/wav',
            'application/x-pdf' => 'application/pdf', default => $sniff,
        };
        // m4a files are reported as video/mp4 or audio/mp4 depending on the container brand: trust the declared/extension audio hint.
        if ($sniff === 'video/mp4' && ($declared === 'audio/mp4' || $ext === 'm4a')) $sniff = 'audio/mp4';
        if ($sniff === 'audio/mp4' && $declared === 'video/mp4' && $ext !== 'm4a') $sniff = 'video/mp4';

        if (isset(self::TYPES[$sniff]) && !in_array($sniff, ['text/plain'], true)) return $sniff;

        // Containers whose sniffed type is generic: confirm by structure.
        if (in_array($sniff, self::GENERIC, true)) {
            $want = $declared ?: null;
            foreach (self::OOXML as $e => [$m, $dir]) {
                if (($ext === $e || $want === $m) && self::zipHas($path, $dir)) return $m;
            }
            foreach (self::OLE as $e => $m) {
                if (($ext === $e || $want === $m) && in_array($sniff, ['application/CDF', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/CDFV2', 'application/octet-stream'], true)) {
                    return self::hasOleHeader($path) ? $m : null;
                }
            }
            if ($sniff === 'text/plain' && ($ext === 'txt' || $declared === 'text/plain')) return 'text/plain'; // reject .html/.php that merely look like text: they have a different extension
            if ($sniff === 'application/x-empty') return null;
            // Ogg container (WhatsApp voice notes are Opus-in-Ogg): finfo only knows some codecs, so check the container magic + a declared/extension audio hint
            if ($sniff === 'application/octet-stream' && ($ext === 'ogg' || $ext === 'oga' || $ext === 'opus' || $declared === 'audio/ogg')
                && @file_get_contents($path, false, null, 0, 4) === 'OggS') return 'audio/ogg';
            // MP3 without an ID3 tag has no magic number finfo recognises: accept a real MPEG audio frame header
            if ($sniff === 'application/octet-stream' && ($ext === 'mp3' || $declared === 'audio/mpeg')) {
                $h = (string)@file_get_contents($path, false, null, 0, 3);
                if (str_starts_with($h, 'ID3') || (strlen($h) >= 2 && ord($h[0]) === 0xFF && (ord($h[1]) & 0xE0) === 0xE0)) return 'audio/mpeg';
            }
        }
        return null;
    }

    private static function zipHas(string $path, string $prefix): bool
    {
        if (!class_exists(\ZipArchive::class)) { // ext-zip missing: entry names are stored in clear in the zip headers (start) and central directory (end)
            $size = (int)@filesize($path); $fh = @fopen($path, 'rb'); if (!$fh) return false;
            $head = (string)fread($fh, 262144); $tail = ''; if ($size > 262144) { fseek($fh, max(0, $size - 262144)); $tail = (string)fread($fh, 262144); } fclose($fh);
            $blob = $head . $tail;
            return str_starts_with($head, "PK") && str_contains($blob, '[Content_Types].xml') && str_contains($blob, $prefix);
        }
        $z = new \ZipArchive();
        if ($z->open($path) !== true) return false;
        $ok = $z->locateName('[Content_Types].xml') !== false && ($z->locateName($prefix . 'document.xml') !== false || $z->locateName($prefix . 'workbook.xml') !== false
            || $z->locateName($prefix . 'presentation.xml') !== false || self::zipPrefix($z, $prefix));
        $z->close();
        return $ok;
    }
    private static function zipPrefix(\ZipArchive $z, string $prefix): bool
    {
        for ($i = 0, $n = min($z->numFiles, 200); $i < $n; $i++) if (str_starts_with((string)$z->getNameIndex($i), $prefix)) return true;
        return false;
    }
    private static function hasOleHeader(string $path): bool
    {
        $h = @file_get_contents($path, false, null, 0, 8);
        return $h === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    }

    // ---- storing ---------------------------------------------------------------------
    /** Persist binary content under a random name; returns the path relative to storage/media. */
    public static function store(string $binary, string $mime, int $channelId): string
    {
        $info = self::info($mime) ?? throw new RuntimeException('Unsupported file type');
        $rel = $channelId . '/' . date('Ym');
        $dir = self::root() . '/' . $rel;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Cannot create media directory');
        $name = bin2hex(random_bytes(16)) . '.' . $info[1];
        if (file_put_contents("$dir/$name", $binary, LOCK_EX) === false) throw new RuntimeException('Cannot write media file');
        return "$rel/$name";
    }

    /**
     * Validate and store a file received from Meta.
     * @param string|null $kindHint the WhatsApp message type (image, document, …) the file arrived as
     * @return array{0:string,1:string,2:int} [relative path, verified mime, size]
     * @throws RuntimeException with a customer-service-friendly reason when the file is refused
     */
    public static function storeInbound(string $binary, ?string $declaredMime, int $channelId, ?string $kindHint = null, ?string $filename = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wam');
        try {
            file_put_contents($tmp, $binary);
            $mime = self::detect($tmp, $filename, $declaredMime);
            if (!$mime) throw new RuntimeException('unsupported or unrecognised file type' . ($declaredMime ? " ($declaredMime)" : ''));
            $kind = self::TYPES[$mime][0];
            if ($kindHint && $kindHint !== 'document' && $kind !== $kindHint && !($kind === 'sticker' && $kindHint === 'image') && !($kind === 'image' && $kindHint === 'sticker')) {
                throw new RuntimeException("the file content ($mime) does not match its declared kind ($kindHint)");
            }
            if (strlen($binary) > self::limitBytes($kind)) throw new RuntimeException('file is larger than the ' . round(self::limitBytes($kind) / 1048576) . ' MB limit for ' . $kind . ' files');
            return [self::store($binary, $mime, $channelId), $mime, strlen($binary)];
        } finally {
            @unlink($tmp);
        }
    }

    /** Validate an uploaded file for sending. Returns [kind, mime]. */
    public static function validateUpload(array $file): array
    {
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('File is larger than the server upload limit');
        if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('Upload failed (code ' . $err . ')');
        if (!is_uploaded_file($file['tmp_name']) && !(defined('MEDIA_TEST') && MEDIA_TEST)) throw new RuntimeException('Invalid upload');
        // Trust the file's content, not the client-supplied type or name.
        $mime = self::detect($file['tmp_name'], $file['name'] ?? null, $file['type'] ?? null);
        if (!$mime || self::TYPES[$mime][0] === 'sticker') {
            throw new RuntimeException('This file type is not supported. Send JPG, PNG, PDF, DOC/DOCX, XLS/XLSX, MP3, OGG or MP4.');
        }
        $kind = self::TYPES[$mime][0];
        $max = self::limitBytes($kind);
        if ((int)$file['size'] > $max || filesize($file['tmp_name']) > $max) {
            throw new RuntimeException(ucfirst($kind) . ' files can be at most ' . round($max / 1048576) . ' MB (WhatsApp limit).');
        }
        if ((int)$file['size'] === 0) throw new RuntimeException('The file is empty.');
        return [$kind, $mime];
    }

    /** Keep an uploaded file we are sending, so the thread can display it later. */
    public static function storeUpload(string $tmp, string $mime, int $channelId): string
    {
        return self::store((string)file_get_contents($tmp), $mime, $channelId);
    }

    /**
     * Make sure a message's media is on disk (retrying a failed inbound download lazily).
     * Returns absolute path or null.
     */
    /** Why the last ensureLocal() call returned null (safe to show to staff: Meta/validation text, never a credential). */
    public static ?string $lastError = null;

    public static function ensureLocal(array $msg, array $channel): ?string
    {
        self::$lastError = null;
        if ($msg['media_path']) {
            $abs = self::absolute($msg['media_path']);
            if ($abs && is_file($abs)) return $abs;
        }
        if (!$msg['media_id'] || $msg['direction'] !== 'in') { self::$lastError = 'No media id was received for this message.'; return null; }
        try {
            $kind = $msg['message_type'] ?? null;
            [$bin, $mime] = Channel::service($channel)->downloadMedia($msg['media_id'], $kind ? self::limitBytes($kind === 'sticker' ? 'sticker' : $kind) : null);
            [$rel, $verified, $size] = self::storeInbound($bin, $mime, (int)$channel['id'], $kind, $msg['media_filename'] ?? null);
            db()->prepare('INSERT INTO message_media (message_id,media_id,mime_type,file_size,storage_path) VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE mime_type=VALUES(mime_type), file_size=VALUES(file_size), storage_path=VALUES(storage_path)')
                ->execute([$msg['id'], $msg['media_id'], $verified, $size, $rel]);
            return self::absolute($rel);
        } catch (\Throwable $e) {
            log_error("media fetch failed for message {$msg['id']}: " . $e->getMessage());
            self::$lastError = mb_substr($e->getMessage(), 0, 200);
            return null;
        }
    }

    /** Resolve a stored relative path, refusing anything that escapes storage/media. */
    public static function absolute(string $rel): ?string
    {
        $p = realpath(self::root() . '/' . $rel);
        return ($p && str_starts_with($p, self::root() . DIRECTORY_SEPARATOR)) ? $p : null;
    }

    public static function isInline(string $mime): bool { return self::info($mime)[3] ?? false; }
}
