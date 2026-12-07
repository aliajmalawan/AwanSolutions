<?php
namespace App\Services;

/**
 * Turns a lead from an external system into (or links it to) a row of the EXISTING `contacts` table — there is no second contact system.
 *
 *  Identity     external_leads UNIQUE(source, external_id) decides "have we seen this lead": re-importing can never create a second link.
 *  Matching     a lead with no link yet is matched to an existing contact by normalised phone (contacts.wa_id, contacts.phone_number) and
 *               normalised e-mail. Exactly one match → link it; several different contacts match → nothing is touched (reported as a conflict);
 *               no match and a valid phone → a new contact.
 *  Never blind  existing contact data is only ever FILLED IN when empty (name, e-mail, phone number). Nothing a customer or an agent wrote is
 *               replaced; the lead's details live in a marked block inside contacts.notes that only this importer edits.
 *  History      conversations, messages and assignments are never touched (the contact id stays the same), and no chat is started.
 *  Idempotent   a content hash per lead: an unchanged lead causes no writes at all.
 */
class LeadImportService
{
    // ---- normalisation ---------------------------------------------------------------------------------------------------
    /**
     * International digits only (no +, spaces, dashes, leading 00). A national number starting with 0 is completed with the country code when one is known.
     * @return ?string 8–15 digits, or null when there is no usable number
     */
    public static function normalizePhone(?string $full, ?string $countryCode = null, ?string $local = null): ?string
    {
        $d = preg_replace('/\D/', '', (string)$full);
        if ($d === '') $d = preg_replace('/\D/', '', (string)$local);
        $cc = preg_replace('/\D/', '', (string)$countryCode);
        if ($d === '') return null;
        if (str_starts_with($d, '00')) $d = substr($d, 2);
        elseif (str_starts_with($d, '0') && $cc !== '') $d = $cc . ltrim($d, '0');
        return strlen($d) >= 8 && strlen($d) <= 15 ? $d : null;
    }

    public static function normalizeEmail(?string $e): ?string
    {
        $e = strtolower(trim((string)$e));
        return $e !== '' && strlen($e) <= 150 && filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
    }

    /** Digits another system might use for the same number: the international form and (when the country code is known) the national 0… form. */
    private static function phoneVariants(string $phone, ?string $countryCode): array
    {
        $v = [$phone];
        $cc = preg_replace('/\D/', '', (string)$countryCode);
        if ($cc !== '' && str_starts_with($phone, $cc) && strlen($phone) > strlen($cc) + 5) $v[] = '0' . substr($phone, strlen($cc));
        return array_values(array_unique($v));
    }

    // ---- search ----------------------------------------------------------------------------------------------------------
    /** @return int[] ids of contacts that match the normalised phone or e-mail (distinct, lowest first) */
    public static function findContacts(?string $phone, ?string $email, ?string $countryCode = null): array
    {
        $ids = [];
        if ($phone) {
            $v = self::phoneVariants($phone, $countryCode);
            $in = implode(',', array_fill(0, count($v), '?'));
            $norm = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone_number,'+',''),' ',''),'-',''),'(',''),')','')";
            $st = db()->prepare("SELECT id FROM contacts WHERE wa_id IN ($in) OR (phone_number IS NOT NULL AND $norm IN ($in))");
            $st->execute(array_merge($v, $v));
            foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = true;
        }
        if ($email) {
            $st = db()->prepare('SELECT id FROM contacts WHERE LOWER(email)=?');
            $st->execute([$email]);
            foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    // ---- import ----------------------------------------------------------------------------------------------------------
    /**
     * @param array{external_id:string,phone:?string,email:?string,name:?string,country_code:?string,status:?string,archived:bool,external_updated_at:?string,label:string,block:string[]} $lead
     *   label = text used for the notes block markers (e.g. "EduPortal lead #57"); block = the lines inside it.
     * @return array{result:string,contact_id:?int}
     *   result: created (new contact) | linked (matched an existing contact, first time) | updated | unchanged | archived | skipped | conflict
     */
    public static function import(string $source, string $integration, array $lead): array
    {
        $ext = (string)$lead['external_id'];
        if ($ext === '' || strlen($ext) > 64) return ['result' => 'skipped', 'contact_id' => null];
        $hash = self::hashOf($lead);
        $upd = $lead['external_updated_at'] ? date('Y-m-d H:i:s', (int)strtotime((string)$lead['external_updated_at'])) : null;

        return db_transaction(function () use ($source, $integration, $lead, $ext, $hash, $upd) {
            $st = db()->prepare('SELECT contact_id, payload_hash FROM external_leads WHERE source=? AND external_id=? FOR UPDATE');
            $st->execute([$source, $ext]);
            $link = $st->fetch() ?: null;
            if ($link && $link['payload_hash'] === $hash) return ['result' => 'unchanged', 'contact_id' => (int)$link['contact_id']];

            if ($lead['archived']) {                                   // an archived lead is never imported; if it was, remember that
                if ($link) {
                    db()->prepare('UPDATE external_leads SET archived=1, lead_status=?, payload_hash=?, external_updated_at=?, last_synced_at=NOW() WHERE source=? AND external_id=?')
                        ->execute([$lead['status'], $hash, $upd, $source, $ext]);
                    return ['result' => 'archived', 'contact_id' => (int)$link['contact_id']];
                }
                return ['result' => 'skipped', 'contact_id' => null];
            }

            $created = false;
            if ($link) {
                $contactId = (int)$link['contact_id'];
            } else {
                $matches = self::findContacts($lead['phone'], $lead['email'], $lead['country_code'] ?? null);
                if (count($matches) > 1) return ['result' => 'conflict', 'contact_id' => null];   // two different customers match: a person must decide
                if ($matches) {
                    $contactId = $matches[0];
                } else {
                    if (!$lead['phone']) return ['result' => 'skipped', 'contact_id' => null];     // no WhatsApp number → no identity to create a contact with
                    $contactId = (new ConversationService())->upsertContact($lead['phone'], $lead['name']);
                    $created = true;
                }
            }

            // fill-in only: existing values win; notes only gain / refresh OUR marked block
            $cur = db()->prepare('SELECT notes FROM contacts WHERE id=?'); $cur->execute([$contactId]);
            $notes = (string)$cur->fetchColumn();
            $newNotes = self::withBlock($notes, $lead['label'], $lead['block']);
            db()->prepare(
                "UPDATE contacts SET name=COALESCE(NULLIF(name,''), ?), email=COALESCE(NULLIF(email,''), ?), phone_number=COALESCE(NULLIF(phone_number,''), ?), notes=? WHERE id=?"
            )->execute([$lead['name'], $lead['email'], $lead['phone'] ? '+' . $lead['phone'] : null, $newNotes !== '' ? $newNotes : null, $contactId]);

            db()->prepare(
                'INSERT INTO external_leads (source,external_id,contact_id,integration_name,lead_status,archived,payload_hash,external_updated_at,last_synced_at) VALUES (?,?,?,?,?,0,?,?,NOW())
                 ON DUPLICATE KEY UPDATE integration_name=VALUES(integration_name), lead_status=VALUES(lead_status), archived=0, payload_hash=VALUES(payload_hash),
                                         external_updated_at=VALUES(external_updated_at), last_synced_at=NOW()'
            )->execute([$source, $ext, $contactId, mb_substr($integration, 0, 60), $lead['status'] !== null ? mb_substr($lead['status'], 0, 30) : null, $hash, $upd]);

            return ['result' => $created ? 'created' : ($link ? 'updated' : 'linked'), 'contact_id' => $contactId];
        });
    }

    public static function hashOf(array $lead): string
    {
        return hash('sha256', json_encode([$lead['phone'], $lead['email'], $lead['name'], $lead['status'], (bool)$lead['archived'], $lead['block']], JSON_UNESCAPED_UNICODE));
    }

    /**
     * DRY RUN: what import() WOULD do, without a single write (no contact, no link, no notes, no automation).
     * $pending carries the phones/ids of leads this same dry run already decided to create, so a second lead with the same number is reported
     * as "linked" (which is what the real import does) instead of a second "created".
     * @param array<string,int> $pending phone => placeholder id, updated by this call
     * @return array{result:string,contact_id:?int,matches:int}
     */
    public static function preview(string $source, array $lead, array &$pending): array
    {
        $ext = (string)$lead['external_id'];
        if ($ext === '' || strlen($ext) > 64) return ['result' => 'skipped', 'contact_id' => null, 'matches' => 0];
        $st = db()->prepare('SELECT contact_id, payload_hash FROM external_leads WHERE source=? AND external_id=?');
        $st->execute([$source, $ext]);
        $link = $st->fetch() ?: null;
        if ($link && $link['payload_hash'] === self::hashOf($lead)) return ['result' => 'unchanged', 'contact_id' => (int)$link['contact_id'], 'matches' => 1];
        if ($lead['archived']) return $link ? ['result' => 'archived', 'contact_id' => (int)$link['contact_id'], 'matches' => 1] : ['result' => 'skipped', 'contact_id' => null, 'matches' => 0];
        if ($link) return ['result' => 'updated', 'contact_id' => (int)$link['contact_id'], 'matches' => 1];
        $m = self::findContacts($lead['phone'], $lead['email'], $lead['country_code'] ?? null);
        if (count($m) > 1) return ['result' => 'conflict', 'contact_id' => null, 'matches' => count($m)];
        if ($m) return ['result' => 'linked', 'contact_id' => $m[0], 'matches' => 1];
        if (!$lead['phone']) return ['result' => 'skipped', 'contact_id' => null, 'matches' => 0];
        if (isset($pending[$lead['phone']])) return ['result' => 'linked', 'contact_id' => null, 'matches' => 1];
        $pending[$lead['phone']] = 1;
        return ['result' => 'created', 'contact_id' => null, 'matches' => 0];
    }

    /** Add or refresh the marked block, leaving every other character of the notes as it was. */
    public static function withBlock(string $notes, string $label, array $lines): string
    {
        $start = "--- $label ---"; $end = "--- end $label ---";
        $block = $start . "\n" . implode("\n", $lines) . "\n" . $end;
        $pattern = '/' . preg_quote($start, '/') . '.*?' . preg_quote($end, '/') . '/s';
        if (preg_match($pattern, $notes)) return preg_replace_callback($pattern, fn() => $block, $notes);
        return $notes === '' ? $block : rtrim($notes) . "\n\n" . $block;
    }

    // ---- lead source (shown in Contacts and the Inbox; filter) ----------------------------------------------------------------------
    /** source key → label shown to agents. Only these keys are ever accepted from a request (they are never put into SQL as typed). */
    public const SOURCES = ['eduportal' => 'EduPortal'];

    /** True once migration 013 (external_leads) is applied — lets the core inbox keep working if the code is uploaded first. */
    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try { $ok = (int)db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='external_leads'")->fetchColumn() === 1; }
            catch (\Throwable) { $ok = false; }
        }
        return $ok;
    }

    public static function label(?string $source): string { return self::SOURCES[(string)$source] ?? (string)$source; }

    /** A request value → a known source key, 'direct' (not a lead), or '' (no filter). */
    public static function cleanSource(mixed $v): string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        return ($v === 'direct' || isset(self::SOURCES[$v])) && self::ready() ? $v : '';
    }

    /** SQL scalar subquery: the lead source (first imported) of the contact in column $contactCol, or NULL. */
    public static function sourceExpr(string $contactCol): string
    {
        return self::ready() ? "(SELECT el.source FROM external_leads el WHERE el.contact_id=$contactCol ORDER BY el.id LIMIT 1)" : 'NULL';
    }

    /** SQL condition for a cleaned source filter on the contact column. $source must come from cleanSource(). */
    public static function sourceCondition(string $contactCol, string $source): string
    {
        if ($source === '' || !self::ready()) return '1=1';
        if ($source === 'direct') return "NOT EXISTS (SELECT 1 FROM external_leads el WHERE el.contact_id=$contactCol)";
        return "EXISTS (SELECT 1 FROM external_leads el WHERE el.contact_id=$contactCol AND el.source='" . $source . "')";
    }

    /** Sources that have at least one imported lead (decides whether the filter is offered). @return array<string,int> */
    public static function sourcesInUse(): array
    {
        if (!self::ready()) return [];
        $out = [];
        foreach (db()->query('SELECT source, COUNT(*) c FROM external_leads GROUP BY source') as $r) if (isset(self::SOURCES[$r['source']])) $out[$r['source']] = (int)$r['c'];
        return $out;
    }

    /** Leads imported from one source (for the Integrations page) */
    public static function count(string $source): int
    {
        $st = db()->prepare('SELECT COUNT(*) FROM external_leads WHERE source=?'); $st->execute([$source]);
        return (int)$st->fetchColumn();
    }
}
