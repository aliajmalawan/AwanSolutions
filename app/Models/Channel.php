<?php
namespace App\Models;

use App\Services\EncryptionService;
use App\Services\WhatsAppService;

/**
 * A WhatsApp Business number (channel). The access token is stored AES-256-GCM encrypted and is write-only:
 * after saving, only a masked hint (last 4 characters) is ever shown.
 */
class Channel
{
    /** Columns safe to send to the browser (never access_token). */
    // Table: whatsapp_channels. The model exposes friendlier keys (name, display_phone, status, …) so views and JS stay simple.
    public const PUBLIC_COLS = 'id, channel_name AS name, business_name, description, phone_number_id, waba_id, business_id AS meta_business_id,
        display_phone_number AS display_phone, color, IF(is_active=1, "active", "inactive") AS status, is_default, token_hint,
        verified_name, quality_rating, api_status, api_error, api_checked_at, webhook_status, webhook_error, webhook_checked_at, last_webhook_at, created_at';
    /** Same plus the encrypted token (server-side use only, never sent to a browser). */
    private const COLS_WITH_TOKEN = self::PUBLIC_COLS . ', encrypted_access_token AS access_token';

    public static function all(?array $onlyIds = null): array
    {
        if ($onlyIds === []) return [];
        $sql = 'SELECT ' . self::PUBLIC_COLS . ' FROM whatsapp_channels';
        $args = [];
        if ($onlyIds !== null) {
            $sql .= ' WHERE id IN (' . implode(',', array_fill(0, count($onlyIds), '?')) . ')';
            $args = $onlyIds;
        }
        $st = db()->prepare($sql . ' ORDER BY is_default DESC, channel_name');
        $st->execute($args);
        return $st->fetchAll();
    }

    /** Full row incl. encrypted token — server-side use only. */
    public static function find(int $id): ?array
    {
        $st = db()->prepare('SELECT ' . self::COLS_WITH_TOKEN . ' FROM whatsapp_channels WHERE id=?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function findByPhoneNumberId(string $pnid): ?array
    {
        $st = db()->prepare('SELECT ' . self::COLS_WITH_TOKEN . ' FROM whatsapp_channels WHERE phone_number_id=?');
        $st->execute([$pnid]);
        return $st->fetch() ?: null;
    }

    public static function service(int|array $channel): WhatsAppService
    {
        return new WhatsAppService(is_array($channel) ? $channel : (self::find($channel) ?? throw new \RuntimeException('Channel not found')));
    }

    /** Masked token for display: only the last 4 characters are ever kept in clear. */
    public static function maskToken(?string $hint): string
    {
        return '••••••••' . ($hint ?? '');
    }

    /**
     * Add a channel. Credentials are verified with Meta first (token, Phone Number ID and the number-to-WABA association).
     * @throws \RuntimeException when Meta rejects the credentials or the number is not part of the given WABA
     */
    public static function create(array $d): int
    {
        $chk = self::verify($d['phone_number_id'], $d['waba_id'] ?: null, $d['access_token']);
        $hasDefault = (int)db()->query("SELECT COUNT(*) FROM whatsapp_channels WHERE is_default=1 AND is_active=1")->fetchColumn() > 0;
        db()->prepare('INSERT INTO whatsapp_channels (channel_name,business_name,description,phone_number_id,waba_id,business_id,display_phone_number,verified_name,quality_rating,color,
                encrypted_access_token,token_hint,is_active,is_default,api_status,api_checked_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
            ->execute([
                $d['name'], $d['business_name'] ?: null, $d['description'] ?: null, $d['phone_number_id'], $d['waba_id'] ?: null, $d['meta_business_id'] ?: null,
                $chk['phone']['display_phone_number'] ?? null, $chk['phone']['verified_name'] ?? null, $chk['phone']['quality_rating'] ?? null, $d['color'],
                EncryptionService::encrypt($d['access_token']), substr($d['access_token'], -4), 1, $hasDefault ? 0 : 1, 'connected',
            ]);
        return (int)db()->lastInsertId();
    }

    /**
     * Update a channel. $d always holds the descriptive fields + status; credential keys
     * (phone_number_id, waba_id, meta_business_id, access_token) are only present when the caller may change them.
     * A blank access_token keeps the stored one. Changed credentials are re-verified with Meta.
     */
    public static function update(int $id, array $d): void
    {
        $row = self::find($id) ?? throw new \RuntimeException('Channel not found');
        $pnid = $d['phone_number_id'] ?? $row['phone_number_id'];
        $waba = array_key_exists('waba_id', $d) ? ($d['waba_id'] ?: null) : $row['waba_id'];
        $meta = array_key_exists('meta_business_id', $d) ? ($d['meta_business_id'] ?: null) : $row['meta_business_id'];
        $newTok = (string)($d['access_token'] ?? '');
        $token = $row['access_token']; $hint = $row['token_hint'];
        $display = $row['display_phone']; $vname = $row['verified_name']; $quality = $row['quality_rating'];
        $apiStatus = $row['api_status']; $apiError = $row['api_error']; $checked = false; $webhookReset = false;

        if ($newTok !== '' || $pnid !== $row['phone_number_id'] || $waba !== $row['waba_id']) {
            $plain = $newTok !== '' ? $newTok : (string)EncryptionService::decrypt($row['access_token']);
            $chk = self::verify($pnid, $waba, $plain);
            $display = $chk['phone']['display_phone_number'] ?? $display;
            $vname = $chk['phone']['verified_name'] ?? $vname;
            $quality = $chk['phone']['quality_rating'] ?? $quality;
            if ($newTok !== '') { $token = EncryptionService::encrypt($plain); $hint = substr($plain, -4); }
            $apiStatus = 'connected'; $apiError = null; $checked = true;
            $webhookReset = $waba !== $row['waba_id'];
        }
        db()->prepare('UPDATE whatsapp_channels SET channel_name=?,business_name=?,description=?,phone_number_id=?,waba_id=?,business_id=?,display_phone_number=?,verified_name=?,quality_rating=?,
                color=?,is_active=?,encrypted_access_token=?,token_hint=?,api_status=?,api_error=?' . ($checked ? ',api_checked_at=NOW()' : '')
                . ($webhookReset ? ",webhook_status='unknown',webhook_error=NULL,webhook_checked_at=NULL" : '') . ' WHERE id=?')
            ->execute([$d['name'], $d['business_name'] ?: null, $d['description'] ?: null, $pnid, $waba, $meta, $display, $vname, $quality,
                $d['color'], $d['status'] === 'active' ? 1 : 0, $token, $hint, $apiStatus, $apiError, $id]);
        self::ensureDefault();
    }

    /** Verify credentials with Meta and enforce the WABA association. */
    private static function verify(string $pnid, ?string $waba, string $token): array
    {
        $chk = WhatsAppService::validate($pnid, $waba, $token);
        if ($chk['waba_match'] === false) {
            throw new \RuntimeException("Phone Number ID $pnid is not a number of WhatsApp Business Account $waba. Check that both IDs belong together.");
        }
        return $chk;
    }

    public static function delete(int $id): void
    {
        db()->prepare('DELETE FROM whatsapp_channels WHERE id=?')->execute([$id]);
        self::ensureDefault();
    }

    public static function countConversations(int $id): int
    {
        $st = db()->prepare('SELECT COUNT(*) FROM conversations WHERE channel_id=?');
        $st->execute([$id]);
        return (int)$st->fetchColumn();
    }

    // ---- default channel ------------------------------------------------------
    public static function setDefault(int $id): bool
    {
        $ch = self::find($id);
        if (!$ch || $ch['status'] !== 'active') return false;
        db()->prepare('UPDATE whatsapp_channels SET is_default=(id=?)')->execute([$id]);
        return true;
    }

    /** Exactly one default whenever an active channel exists; an inactive channel can never be the default. */
    public static function ensureDefault(): void
    {
        db()->exec('UPDATE whatsapp_channels SET is_default=0 WHERE is_active=0');
        if ((int)db()->query('SELECT COUNT(*) FROM whatsapp_channels WHERE is_default=1')->fetchColumn() === 0) {
            db()->exec('UPDATE whatsapp_channels SET is_default=1 WHERE is_active=1 ORDER BY id LIMIT 1');
        }
    }

    // ---- status tracking ------------------------------------------------------
    /** Persist the outcome of a "Test connection". $err = null on success. */
    public static function recordApiCheck(int $id, ?array $chk, ?string $err, ?string $tokenHint = null): void
    {
        if ($err !== null) {
            db()->prepare("UPDATE whatsapp_channels SET api_status='error',api_error=?,api_checked_at=NOW() WHERE id=?")->execute([mb_substr($err, 0, 300), $id]);
            return;
        }
        db()->prepare("UPDATE whatsapp_channels SET api_status='connected',api_error=NULL,api_checked_at=NOW(),display_phone_number=COALESCE(?,display_phone_number),
                verified_name=COALESCE(?,verified_name),quality_rating=COALESCE(?,quality_rating),token_hint=COALESCE(token_hint,?) WHERE id=?")
            ->execute([$chk['phone']['display_phone_number'] ?? null, $chk['phone']['verified_name'] ?? null, $chk['phone']['quality_rating'] ?? null, $tokenHint, $id]);
    }

    /** The subscription belongs to the WABA, so its state is stored on every channel under that WABA. */
    public static function recordWebhookCheck(string $waba, string $status, ?string $err = null): void
    {
        db()->prepare('UPDATE whatsapp_channels SET webhook_status=?,webhook_error=?,webhook_checked_at=NOW() WHERE waba_id=?')
            ->execute([$status, $err ? mb_substr($err, 0, 300) : null, $waba]);
    }

    /** One entry per distinct WABA with the channels under it. */
    public static function wabaGroups(?array $onlyIds = null): array
    {
        $rows = [];
        foreach (self::all($onlyIds) as $c) {
            if (!$c['waba_id']) continue;
            $w = $c['waba_id'];
            $rows[$w] ??= ['waba_id' => $w, 'channels' => [], 'webhook_status' => $c['webhook_status'], 'webhook_error' => $c['webhook_error'], 'webhook_checked_at' => $c['webhook_checked_at']];
            $rows[$w]['channels'][] = $c['name'];
        }
        return array_values($rows);
    }

    /** A usable token for any active channel of this WABA (decrypted server-side only). */
    public static function serviceForWaba(string $waba): WhatsAppService
    {
        $st = db()->prepare('SELECT ' . self::COLS_WITH_TOKEN . ' FROM whatsapp_channels WHERE waba_id=? AND is_active=1 ORDER BY is_default DESC, id LIMIT 1');
        $st->execute([$waba]);
        $row = $st->fetch() ?: throw new \RuntimeException('No active channel is configured for this WhatsApp Business Account');
        return new WhatsAppService($row);
    }
}
