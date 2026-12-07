<?php
namespace App\Controllers;

use App\Models\Channel;
use App\Services\{AuditService, ConversationService, LeadImportService};

/**
 * One contact per WhatsApp ID (contacts.wa_id is unique). The same customer writing to two of our numbers is
 * therefore ONE contact with TWO conversations (unique per number + contact), never two contacts.
 */
class ContactController
{
    private const PER_PAGE = 30;

    public function index(): void
    {
        $q = trim((string)input('q', ''));
        $page = max(1, (int)input('page', 1));
        $allowed = allowed_channel_ids();
        $channelId = (int)input('channel_id', 0);
        if ($channelId && $allowed !== null && !in_array($channelId, $allowed, true)) $channelId = 0;

        // Conversations the user may see, optionally limited to one number; all figures below respect that scope.
        $scope = conv_scope('cv') . ($channelId ? ' AND cv.channel_id=' . $channelId : '');
        $where = []; $args = [];
        if (conv_scope('x') !== '' || $channelId) {
            // restricted users (and the channel filter) only list contacts that have a visible conversation
            $where[] = 'EXISTS (SELECT 1 FROM conversations cv WHERE cv.contact_id=ct.id' . $scope . ')';
        }
        $source = LeadImportService::cleanSource(input('source', ''));
        if ($source !== '') $where[] = LeadImportService::sourceCondition('ct.id', $source);
        if ($q !== '') {
            $where[] = '(ct.name LIKE ? OR ct.wa_id LIKE ? OR ct.phone_number LIKE ? OR ct.email LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like, $like);
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $st = db()->prepare("SELECT COUNT(*) FROM contacts ct$w");
        $st->execute($args);
        $total = (int)$st->fetchColumn();

        $sort = input('sort', 'recent');
        $order = match ($sort) { 'name' => 'ct.name IS NULL, ct.name, ct.id', 'new' => 'ct.created_at DESC, ct.id DESC', default => 'last_interaction IS NULL, last_interaction DESC, ct.id DESC' };
        $st = db()->prepare("SELECT ct.*, " . LeadImportService::sourceExpr('ct.id') . " AS lead_source,
                (SELECT COUNT(*) FROM conversations cv WHERE cv.contact_id=ct.id$scope) AS conv_count,
                (SELECT MAX(cv.last_message_at) FROM conversations cv WHERE cv.contact_id=ct.id$scope) AS last_interaction
            FROM contacts ct$w ORDER BY $order LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $st->execute($args);
        $contacts = $st->fetchAll();

        $convs = [];
        if ($contacts) {
            $ids = implode(',', array_map('intval', array_column($contacts, 'id')));
            $rows = db()->query("SELECT cv.id,cv.contact_id,cv.channel_id,ch.channel_name AS name,ch.color FROM conversations cv JOIN whatsapp_channels ch ON ch.id=cv.channel_id WHERE cv.contact_id IN ($ids)$scope ORDER BY ch.channel_name")->fetchAll();
            foreach ($rows as $r) $convs[$r['contact_id']][] = $r;
        }

        view('contacts/index', [
            'title' => 'Contacts', 'active' => 'contacts', 'contacts' => $contacts, 'convs' => $convs, 'q' => $q, 'sort' => $sort,
            'channelId' => $channelId, 'source' => $source, 'sources' => LeadImportService::sourcesInUse(), 'page' => $page, 'pages' => max(1, (int)ceil($total / self::PER_PAGE)), 'total' => $total,
            'channels' => Channel::all($allowed),
        ]);
    }

    /** Contact details + the conversation history on every number the user may see. */
    public function show(): void
    {
        $id = (int)input('id');
        $st = db()->prepare('SELECT * FROM contacts WHERE id=?');
        $st->execute([$id]);
        $contact = $st->fetch();
        if (!$contact) abort(404);

        $st = db()->prepare("SELECT cv.id,cv.channel_id,cv.status,cv.unread_count,cv.created_at,cv.last_message_at,cv.last_inbound_at,cv.last_message_preview,
                ch.channel_name,ch.color,ch.display_phone_number AS display_phone,u.name AS agent_name,
                (SELECT COUNT(*) FROM messages m WHERE m.conversation_id=cv.id) AS msg_count
            FROM conversations cv JOIN whatsapp_channels ch ON ch.id=cv.channel_id LEFT JOIN users u ON u.id=cv.assigned_agent_id
            WHERE cv.contact_id=?" . conv_scope('cv') . ' ORDER BY COALESCE(cv.last_message_at,cv.created_at) DESC');
        $st->execute([$id]);
        $convs = $st->fetchAll();
        if (!$convs && conv_scope('x') !== '') abort(403); // restricted users see only contacts they have a chat with

        $allowed = allowed_channel_ids();
        $have = array_column($convs, 'channel_id');
        $external = [];   // the lead tables exist only after migration 013: until then the contact page simply has no lead panel
        if (LeadImportService::ready()) {
            $ext = db()->prepare('SELECT source, external_id, integration_name, lead_status, archived, first_imported_at, last_synced_at FROM external_leads WHERE contact_id=? ORDER BY id');
            $ext->execute([$id]);
            $external = $ext->fetchAll();
        }
        view('contacts/show', [
            'title' => $contact['name'] ?: '+' . $contact['wa_id'], 'active' => 'contacts', 'c' => $contact, 'convs' => $convs, 'external' => $external, 'followups' => \App\Services\LeadAutomationService::history(20, $id),
            'optedOut' => \App\Services\LeadAutomationService::ready() && \App\Services\LeadAutomationService::optedOut($id),
            // numbers this customer has not been contacted on yet
            'otherChannels' => array_values(array_filter(Channel::all($allowed), fn($ch) => $ch['status'] === 'active' && !in_array($ch['id'], $have))),
        ]);
    }

    /** Add a contact by hand; optionally start a conversation on a number right away. */
    public function store(): void
    {
        $wa = preg_replace('/\D/', '', (string)input('phone'));
        $name = trim((string)input('name')) ?: null;
        $email = trim((string)input('email'));
        $channelId = (int)input('channel_id');
        if (strlen($wa) < 8 || strlen($wa) > 15) { flash('danger', 'Enter the WhatsApp number in international format, e.g. 923001234567.'); redirect('/contacts'); }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('danger', 'Invalid email address.'); redirect('/contacts'); }
        $restricted = conv_scope('x') !== '';   // sees only contacts that have a conversation on their numbers
        if ($restricted && !$channelId) { flash('danger', 'Choose a WhatsApp number: you only see contacts you have a conversation with.'); redirect('/contacts'); }
        if ($channelId) $this->assertChannel($channelId);

        $svc = new ConversationService();
        $existing = db()->prepare('SELECT id FROM contacts WHERE wa_id=?'); $existing->execute([$wa]);
        $isNew = !$existing->fetchColumn();
        $cid = $svc->upsertContact($wa, $name);
        db()->prepare('UPDATE contacts SET phone_number=COALESCE(phone_number,?), email=COALESCE(NULLIF(?,\'\'),email), notes=COALESCE(NULLIF(?,\'\'),notes) WHERE id=?')
            ->execute(['+' . $wa, $email, trim((string)input('notes')), $cid]);
        AuditService::log($isNew ? 'contact.create' : 'contact.add_existing', 'contact', $cid);

        if ($channelId) {
            $convId = $svc->upsertConversation($channelId, $cid);
            if ($restricted && !can('conversations.view_all')) ConversationService::assign($convId, (int)auth_user()['id'], (int)auth_user()['id'], true);
            redirect('/inbox?c=' . $convId);
        }
        flash('success', $isNew ? 'Contact added.' : 'That number already exists; opened the existing contact.');
        redirect('/contacts/view?id=' . $cid);
    }

    public function update(): void
    {
        $id = (int)input('id');
        $email = trim((string)input('email'));
        $back = '/contacts/view?id=' . $id;
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('danger', 'Invalid email address.'); redirect($back); }
        if ($cs = conv_scope('cv')) { // may only edit contacts they can see
            $ok = db()->prepare('SELECT 1 FROM conversations cv WHERE cv.contact_id=?' . $cs);
            $ok->execute([$id]);
            if (!$ok->fetchColumn()) abort(403);
        }
        // The WhatsApp ID is the identity (and how webhooks find the contact), so it is not editable here.
        $phone = trim((string)input('phone_number'));
        db()->prepare('UPDATE contacts SET name=?, phone_number=?, email=?, notes=? WHERE id=?')
            ->execute([trim((string)input('name')) ?: null, $phone !== '' ? mb_substr($phone, 0, 32) : null, $email ?: null, trim((string)input('notes')) ?: null, $id]);
        AuditService::log('contact.update', 'contact', $id);
        flash('success', 'Contact saved.');
        redirect($back);
    }

    /** Open (creating if needed) a conversation with this contact on the chosen number. */
    public function message(): void
    {
        $channelId = (int)input('channel_id');
        $this->assertChannel($channelId);
        $wa = preg_replace('/\D/', '', (string)input('phone'));
        if (strlen($wa) < 8 || strlen($wa) > 15) { flash('danger', 'Enter the number in international format, e.g. 923001234567.'); redirect('/contacts'); }
        $svc = new ConversationService();
        $cid = $svc->upsertContact($wa, trim((string)input('name')) ?: null);
        $convId = $svc->upsertConversation($channelId, $cid);
        if (conv_scope('x') !== '' && !can('conversations.view_all')) ConversationService::assign($convId, (int)auth_user()['id'], (int)auth_user()['id'], true);
        redirect('/inbox?c=' . $convId);
    }

    private function assertChannel(int $channelId): void
    {
        $allowed = allowed_channel_ids();
        if (!Channel::find($channelId) || ($allowed !== null && !in_array($channelId, $allowed, true))) abort(403);
    }
}
