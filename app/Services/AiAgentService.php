<?php
namespace App\Services;

/**
 * AI Employees: the AI team, its tasks and its activity (migration 017).
 *
 *  - The inbox's own automations record their work automatically through the hooks below (record* methods):
 *      n8n_reply     a customer message queued for the n8n AI → task queued → running (delivered to n8n) → completed (reply sent) / failed
 *      rules         every built-in automatic reply → completed / failed task
 *      lead_followup every EduPortal lead template → completed / failed task
 *  - Any other agent (content planner, researcher …) reports through POST /api/n8n/agent-task (handleApi), authenticated like /api/n8n/reply.
 *  - Every hook is best-effort: it never throws and is a no-op until migration 017 is applied.
 */
final class AiAgentService
{
    public const STATUSES = ['queued', 'running', 'needs_approval', 'completed', 'failed', 'cancelled'];
    public const OPEN = ['queued', 'running', 'needs_approval'];
    /** active = at work; paused = stopped by the owner; planned = a role on the roadmap, never active or connected until activated */
    public const AGENT_STATUSES = ['active' => 'Active', 'paused' => 'Paused', 'planned' => 'Planned'];
    /** activity event kinds => [label, tone, icon] (tone: run|ok|warn|bad|off|info) */
    public const EVENT_KINDS = [
        'received' => ['Received a task', 'info', 'fa-inbox'], 'started' => ['Started processing', 'run', 'fa-play'],
        'response' => ['Generated a response', 'info', 'fa-message'], 'approval_requested' => ['Asked for approval', 'warn', 'fa-user-check'],
        'completed' => ['Completed', 'ok', 'fa-circle-check'], 'escalated' => ['Escalated to a human', 'warn', 'fa-person-circle-exclamation'],
        'error' => ['Error', 'bad', 'fa-triangle-exclamation'], 'cancelled' => ['Cancelled', 'off', 'fa-ban'],
        'handoff' => ['Handed over work', 'info', 'fa-share'], 'approval' => ['Approval decision', 'ok', 'fa-gavel'],
        'log' => ['Update', 'off', 'fa-circle-info'], 'status' => ['Status change', 'off', 'fa-toggle-on'],
    ];
    public const MIGRATIONS = ['017_ai_agents.php', '018_ai_agent_roster.php', '019_social_media_department.php', '020_ai_agent_refs_and_secrets.php', '021_ai_task_commands.php'];
    /** execution reference systems => label (ai_agent_task_refs.system) */
    public const REF_SYSTEMS = ['n8n_execution' => 'n8n execution', 'n8n_workflow' => 'n8n workflow', 'n8n_event' => 'n8n event id', 'n8n_reply' => 'n8n reply id',
        'inbox_message' => 'Inbox message', 'whatsapp_message' => 'WhatsApp message id', 'lead_followup' => 'Lead follow-up', 'external' => 'Your id (external_id)'];
    public const PLATFORMS = ['n8n' => 'n8n', 'builtin' => 'Built-in', 'make' => 'Make.com', 'zapier' => 'Zapier', 'custom' => 'Custom API'];
    /** an n8n_reply task still waiting after this long is closed as "no reply" (the AI may legitimately stay silent) */
    private const STALE_MINUTES = 30;

    private static ?bool $ready = null;
    private static array $bySource = [];

    // ------------------------------------------------------------------ setup
    public static function ready(): bool
    {
        if (self::$ready !== null) return self::$ready;
        try { db()->query('SELECT department FROM ai_agents LIMIT 1'); db()->query('SELECT status FROM ai_agent_events LIMIT 1'); db()->query('SELECT requires FROM ai_departments LIMIT 1'); db()->query('SELECT callback_enc FROM ai_agents LIMIT 1'); db()->query('SELECT 1 FROM ai_agent_task_refs LIMIT 1'); db()->query('SELECT 1 FROM ai_agent_tasks LIMIT 1'); db()->query('SELECT 1 FROM ai_agent_events LIMIT 1'); db()->query('SELECT 1 FROM ai_task_commands LIMIT 1'); return self::$ready = true; }
        catch (\Throwable) { return self::$ready = false; }
    }

    /** Apply migrations 017 + 018 from the browser (cPanel without a terminal). Idempotent; records them in `migrations` like database/migrate.php. */
    public static function install(): void
    {
        $pdo = db();
        $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(150) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
        foreach (self::MIGRATIONS as $m) {
            (require __DIR__ . '/../../database/migrations/' . $m)($pdo);
            $pdo->prepare('INSERT IGNORE INTO migrations (name) VALUES (?)')->execute([$m]);
        }
        self::$ready = null;
    }

    // ------------------------------------------------------------------ agents
    public static function agents(): array
    {
        return db()->query('SELECT * FROM ai_agents ORDER BY sort, name')->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $st = db()->prepare('SELECT * FROM ai_agents WHERE id=?'); $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** The agent's approval callback (decrypted). Never rendered or returned by any endpoint — only used server-side to notify n8n. */
    public static function callbackUrl(array $row): ?string
    {
        if (empty($row['callback_enc'])) return null;
        try { return EncryptionService::decrypt((string)$row['callback_enc']) ?: null; }
        catch (\Throwable $e) { log_error('ai agent callback decrypt failed: ' . $e->getMessage()); return null; }
    }

    /** Encrypt a callback URL for storage (null clears it). */
    public static function encryptCallback(?string $url): ?string
    {
        return $url === null || $url === '' ? null : EncryptionService::encrypt($url);
    }

    // ------------------------------------------------------------------ execution references
    public static function addRefs(int $taskId, array $refs): void
    {
        $st = db()->prepare('INSERT IGNORE INTO ai_agent_task_refs (task_id,system,ref,created_at) VALUES (?,?,?,NOW())');
        foreach ($refs as [$sys, $ref]) {
            $ref = trim((string)$ref);
            if ($ref === '' || !isset(self::REF_SYSTEMS[$sys])) continue;
            $st->execute([$taskId, $sys, mb_substr(redact_secrets($ref), 0, 150)]);
        }
    }

    /** @return array<int,array{system:string,label:string,ref:string}> */
    public static function refs(int $taskId): array
    {
        $st = db()->prepare('SELECT system, ref FROM ai_agent_task_refs WHERE task_id=? ORDER BY id'); $st->execute([$taskId]);
        return array_map(fn($r) => ['system' => $r['system'], 'label' => self::REF_SYSTEMS[$r['system']] ?? $r['system'], 'ref' => $r['ref']], $st->fetchAll());
    }

    // ------------------------------------------------------------------ departments
    /** Departments with their agent counts and state: active | planned | locked (needs an integration that is not built). */
    public static function departments(): array
    {
        $rows = db()->query("SELECT d.*, COUNT(a.id) AS agents, COALESCE(SUM(a.status='active'),0) AS active, COALESCE(SUM(a.status='planned'),0) AS planned
                             FROM ai_departments d LEFT JOIN ai_agents a ON a.department=d.name GROUP BY d.id ORDER BY d.sort, d.name")->fetchAll();
        foreach ($rows as &$d) {
            $d['locked'] = self::requirementMissing($d['requires']);
            $d['state'] = $d['locked'] ? 'locked' : ((int)$d['active'] > 0 ? 'active' : 'planned');
        }
        return $rows;
    }

    public static function department(string $slug): ?array
    {
        foreach (self::departments() as $d) if ($d['slug'] === $slug) return $d;
        return null;
    }

    /** true when the department needs an integration that does not exist yet (its agents must stay planned). */
    public static function departmentLocked(?string $name): bool
    {
        if (!$name) return false;
        $st = db()->prepare('SELECT requires FROM ai_departments WHERE name=?'); $st->execute([$name]);
        return self::requirementMissing($st->fetchColumn() ?: null);
    }

    private static function requirementMissing(?string $req): bool
    {
        return match ($req) { null, '' => false, 'social_media' => !SocialMediaService::enabled(), default => true };
    }

    public static function findBySlug(string $slug): ?array
    {
        $st = db()->prepare('SELECT * FROM ai_agents WHERE slug=?'); $st->execute([$slug]);
        return $st->fetch() ?: null;
    }

    private static function reselect(string $source): ?int
    {
        $st = db()->prepare("SELECT id FROM ai_agents WHERE source=? AND status='active'"); $st->execute([$source]);
        $id = $st->fetchColumn();
        return self::$bySource[$source] = $id ? (int)$id : null;
    }

    /** Validated agent fields from a form or API. @throws \InvalidArgumentException */
    public static function cleanAgent(array $in, ?array $existing = null): array
    {
        $s = fn(string $k, int $max) => mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
        $d = [
            'name' => $s('name', 100), 'role' => $s('role', 120), 'department' => $s('department', 80) ?: null, 'description' => $s('description', 500) ?: null,
            'responsibilities' => mb_substr(trim(preg_replace("/\r\n?/", "\n", (string)($in['responsibilities'] ?? ''))), 0, 3000) ?: null,
            'icon' => preg_match('/^fa-[a-z0-9-]{2,36}$/', (string)($in['icon'] ?? '')) ? $in['icon'] : 'fa-robot',
            'color' => preg_match('/^#[0-9a-f]{6}$/i', (string)($in['color'] ?? '')) ? strtoupper($in['color']) : '#2563EB',
            'model' => $s('model', 80) ?: null,
            'platform' => array_key_exists((string)($in['platform'] ?? ''), self::PLATFORMS) ? $in['platform'] : 'n8n',
            'workflow_url' => $s('workflow_url', 300) ?: null, 'callback_url' => $s('callback_url', 300) ?: null,
            'status' => array_key_exists((string)($in['status'] ?? ''), self::AGENT_STATUSES) ? (string)$in['status'] : 'active',
        ];
        if ($d['name'] === '') throw new \InvalidArgumentException('Give the AI employee a name.');
        if ($d['role'] === '') throw new \InvalidArgumentException('Describe the role, e.g. "Social media content planner".');
        foreach (['workflow_url' => 'Workflow link', 'callback_url' => 'Approval callback URL'] as $k => $label) {
            if ($d[$k] !== null && !preg_match('#^https?://[^\s"<>]+$#i', $d[$k])) throw new \InvalidArgumentException("$label must be a full http(s) URL.");
        }
        if ($d['callback_url'] !== null) self::assertCallbackHost($d['callback_url']);
        if ($d['status'] !== 'planned' && self::departmentLocked($d['department']))
            throw new \InvalidArgumentException("The {$d['department']} department is planned: its AI employees stay “Planned” until its integrations are built. Save it as Planned.");
        if ($existing && $existing['source']) {
            $d['platform'] = $existing['platform']; // built-in agents keep their wiring
            if ($d['status'] === 'planned') throw new \InvalidArgumentException('A built-in agent is already working; pause it instead of marking it planned.');
        }
        return $d;
    }

    /** Callbacks may only go to the same host as the configured n8n webhook (no arbitrary outbound requests from the server). */
    private static function assertCallbackHost(string $url): void
    {
        $n8nHost = strtolower((string)parse_url(N8nService::url(), PHP_URL_HOST));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($n8nHost === '' || $host !== $n8nHost) throw new \InvalidArgumentException('The approval callback must be on your n8n server' . ($n8nHost ? " ($n8nHost)" : ' (set N8N_WEBHOOK_URL first)') . '.');
        if (env('APP_ENV') !== 'testing' && !str_starts_with(strtolower($url), 'https://')) throw new \InvalidArgumentException('The approval callback must use https://');
        // never the inbox's own Inbox → n8n webhook: that is the existing message contract of the live Master workflow
        $main = rtrim(strtolower((string)parse_url(N8nService::url(), PHP_URL_PATH)), '/');
        if ($main !== '' && rtrim(strtolower((string)parse_url($url, PHP_URL_PATH)), '/') === $main)
            throw new \InvalidArgumentException('That is the inbox’s main n8n webhook (Inbox → n8n messages). Use a separate webhook in a separate workflow for approvals.');
    }

    /** Approval callbacks call an n8n webhook = they run a workflow. OFF unless the server's .env says AI_N8N_CALLBACKS=true. */
    public static function callbacksEnabled(): bool
    {
        return filter_var((string)env('AI_N8N_CALLBACKS', 'false'), FILTER_VALIDATE_BOOLEAN);
    }

    public static function slugFor(string $name): string
    {
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'agent';
        $base = mb_substr($base, 0, 50); $slug = $base; $i = 2;
        while (self::findBySlug($slug)) $slug = $base . '-' . $i++;
        return $slug;
    }

    // ------------------------------------------------------------------ tasks
    /**
     * Create or update a task, keyed by (agent, external_id). Status only moves forward from a finished state when explicitly re-opened.
     * @return int task id
     */
    public static function upsertTask(int $agentId, array $t): int
    {
        $pdo = db();
        $ext = isset($t['external_id']) && $t['external_id'] !== '' ? mb_substr((string)$t['external_id'], 0, 100) : null;
        $status = in_array($t['status'] ?? '', self::STATUSES, true) ? $t['status'] : 'queued';
        $cur = null;
        if ($ext !== null) { $st = $pdo->prepare('SELECT * FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$agentId, $ext]); $cur = $st->fetch() ?: null; }
        $progress = isset($t['progress']) ? max(0, min(100, (int)$t['progress'])) : null; // null = the source did not report a percentage
        $finished = in_array($status, ['completed', 'failed', 'cancelled'], true);

        if (!$cur) {
            $pdo->prepare('INSERT INTO ai_agent_tasks (agent_id,external_id,parent_task_id,title,kind,status,progress,conversation_id,input_summary,output,error,created_at,started_at,finished_at,duration_ms,updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?,?,NOW())')
                ->execute([$agentId, $ext, $t['parent_task_id'] ?? null, mb_substr(redact_secrets(trim((string)($t['title'] ?? 'Task'))), 0, 200) ?: 'Task', $t['kind'] ?? null, $status, $progress,
                    $t['conversation_id'] ?? null, isset($t['input']) ? mb_substr(redact_secrets((string)$t['input']), 0, 1000) : null, isset($t['output']) ? mb_substr(redact_secrets((string)$t['output']), 0, 20000) : null,
                    isset($t['error']) ? mb_substr(redact_secrets((string)$t['error']), 0, 500) : null,
                    $status === 'queued' ? null : date('Y-m-d H:i:s'), $finished ? date('Y-m-d H:i:s') : null, $finished ? (int)($t['duration_ms'] ?? 0) ?: null : null]);
            $id = (int)$pdo->lastInsertId();
            if (!empty($t['refs'])) self::addRefs($id, $t['refs']);
            [$k, $m] = self::eventFor($status, (string)($t['title'] ?? 'Task'), true, $t['error'] ?? null);
            self::event($agentId, $id, $t['note'] ?? $m, $k, null, $status);
            self::touch($agentId);
            return $id;
        }

        $sets = ['updated_at=NOW()']; $args = [];
        if (!empty($t['refs'])) self::addRefs((int)$cur['id'], $t['refs']);
        foreach (['title' => 200, 'kind' => 40] as $k => $max) if (isset($t[$k]) && trim((string)$t[$k]) !== '') { $sets[] = "$k=?"; $args[] = mb_substr(redact_secrets(trim((string)$t[$k])), 0, $max); }
        if (isset($t['input'])) { $sets[] = 'input_summary=?'; $args[] = mb_substr(redact_secrets((string)$t['input']), 0, 1000); }
        if (isset($t['output'])) {
            $t['output'] = redact_secrets((string)$t['output']);
            $sets[] = 'output=?'; $args[] = mb_substr((string)$t['output'], 0, 20000);
            if ((string)$t['output'] !== (string)$cur['output'] && empty($t['no_response_event'])) // a new result from the agent
                self::event($agentId, (int)$cur['id'], 'Generated a response for “' . mb_substr((string)$cur['title'], 0, 120) . '”: ' . mb_strimwidth(preg_replace('/\s+/', ' ', (string)$t['output']), 0, 160, '…'), 'response', null, $cur['status']);
        }
        if (isset($t['error'])) { $sets[] = 'error=?'; $args[] = mb_substr(redact_secrets((string)$t['error']), 0, 500); }
        if (isset($t['conversation_id'])) { $sets[] = 'conversation_id=?'; $args[] = (int)$t['conversation_id'] ?: null; }
        if ($progress !== null) { $sets[] = 'progress=?'; $args[] = $progress; }
        if (isset($t['status']) && $status !== $cur['status']) {
            $sets[] = 'status=?'; $args[] = $status;
            if ($cur['started_at'] === null && $status !== 'queued') $sets[] = 'started_at=NOW()';
            if ($finished) { $sets[] = 'finished_at=NOW()'; $sets[] = 'duration_ms=?'; $args[] = isset($t['duration_ms']) ? (int)$t['duration_ms'] : max(0, (int)((time() - strtotime((string)($cur['started_at'] ?? $cur['created_at']))) * 1000)); }
            else { $sets[] = 'finished_at=NULL'; }
            if ($status === 'needs_approval') { $sets[] = 'decision=NULL'; $sets[] = 'decided_at=NULL'; $sets[] = 'decided_by=NULL'; }
            [$k, $m] = self::eventFor($status, (string)($t['title'] ?? $cur['title']), false, $t['error'] ?? null);
            self::event($agentId, (int)$cur['id'], $t['note'] ?? $m, $k, null, $status);
        }
        $args[] = $cur['id'];
        $pdo->prepare('UPDATE ai_agent_tasks SET ' . implode(',', $sets) . ' WHERE id=?')->execute($args);
        self::touch($agentId);
        return (int)$cur['id'];
    }

    /**
     * What to show for an open task's progress. A percentage only when the agent itself reported one (n8n "progress");
     * otherwise the real execution state — never an invented number. @return array{pct:?int,text:string}
     */
    public static function progressInfo(string $status, $progress, ?string $source): array
    {
        $pct = $progress === null || $progress === '' ? null : max(0, min(100, (int)$progress));
        $text = match ($status) {
            'queued' => $source === 'n8n_reply' ? 'Queued — waiting to be sent to n8n' : 'Queued — not started yet',
            'running' => $source === 'n8n_reply' ? 'Running — n8n has the message, waiting for the AI reply' : ($pct === null ? 'Running — no progress percentage reported' : "Running — $pct% reported"),
            'needs_approval' => 'Waiting for your approval',
            default => self::EVENT_KINDS[['completed' => 'completed', 'failed' => 'error'][$status] ?? 'cancelled'][0],
        };
        return ['pct' => in_array($status, ['queued', 'running'], true) ? $pct : null, 'text' => $text];
    }

    /** The activity event for a task entering $status. @return array{0:string,1:string} [kind, message] */
    private static function eventFor(string $status, string $title, bool $new, ?string $error): array
    {
        $title = '“' . mb_substr($title, 0, 160) . '”';
        $err = $error ? ' — ' . mb_strimwidth(redact_secrets($error), 0, 200, '…') : '';
        return match ($status) {
            'queued' => ['received', ($new ? 'Received a task: ' : 'Re-queued: ') . $title],
            'running' => ['started', ($new ? 'Received and started: ' : 'Started processing ') . $title],
            'needs_approval' => ['approval_requested', "Sent $title for approval"],
            'completed' => ['completed', "Completed $title"],
            'failed' => ['error', "Error on $title$err"],
            default => ['cancelled', "Cancelled $title$err"],
        };
    }

    public static function event(int $agentId, ?int $taskId, string $message, string $kind = 'log', ?int $toAgentId = null, ?string $status = null): void
    {
        db()->prepare('INSERT INTO ai_agent_events (agent_id,task_id,to_agent_id,kind,status,message,created_at) VALUES (?,?,?,?,?,?,NOW())')
            ->execute([$agentId, $taskId, $toAgentId, mb_substr($kind, 0, 20), $status, mb_substr(redact_secrets($message), 0, 500)]);
    }

    private static function touch(int $agentId): void
    {
        db()->prepare('UPDATE ai_agents SET last_seen_at=NOW() WHERE id=?')->execute([$agentId]);
    }

    /** Approve / reject a task waiting for approval. Tells the agent's n8n callback (if any) and records who decided. */
    public static function decide(int $taskId, string $decision, ?string $note, int $userId, string $userName): array
    {
        $decision = $decision === 'approve' ? 'approved' : 'rejected';
        $st = db()->prepare('SELECT t.*, a.callback_enc, a.name AS agent_name, a.slug FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE t.id=?');
        $st->execute([$taskId]);
        $t = $st->fetch();
        if (!$t) throw new \RuntimeException('Task not found.');
        if ($t['status'] !== 'needs_approval') throw new \RuntimeException('This task is not waiting for approval any more.');
        $note = $note !== null ? mb_substr(trim($note), 0, 500) : null;
        $u = db()->prepare("UPDATE ai_agent_tasks SET decision=?, decision_note=?, decided_by=?, decided_at=NOW(), status=?, progress=IF(?='completed',100,progress),
                                   finished_at=IF(?='running',NULL,NOW()), updated_at=NOW() WHERE id=? AND status='needs_approval'");
        $t['callback_was_set'] = !empty($t['callback_enc']);
        $t['callback_url'] = self::callbacksEnabled() ? self::callbackUrl($t) : null; unset($t['callback_enc']); // decrypted only for this request; read-only mode = never called
        $next = $decision === 'approved' ? ($t['callback_url'] ? 'running' : 'completed') : 'cancelled'; // with a callback the workflow continues (e.g. publishes)
        $u->execute([$decision, $note ?: null, $userId, $next, $next, $next, $taskId]);
        if ($u->rowCount() !== 1) throw new \RuntimeException('This task was decided a moment ago by someone else.');
        self::event((int)$t['agent_id'], $taskId, ucfirst($decision) . " by $userName: " . mb_substr($t['title'], 0, 150) . ($note ? " — “{$note}”" : ''), 'approval', null, $next);
        $sent = null;
        if ($t['callback_url']) $sent = self::callback($t, $decision, $note, $userName);
        return ['decision' => $decision, 'status' => $next, 'callback' => $sent ?? (!empty($t['callback_was_set']) ? 'off (read-only mode: n8n reads the decision with action "get")' : null)];
    }

    /** POST the decision to the agent's n8n webhook. Best effort; the decision is stored either way and n8n can also poll it. */
    private static function callback(array $t, string $decision, ?string $note, string $by): string
    {
        try { self::assertCallbackHost((string)$t['callback_url']); } catch (\InvalidArgumentException $e) { return 'not sent: ' . $e->getMessage(); }
        $body = json_encode(['event_type' => 'ai_task.decision', 'agent' => $t['slug'], 'task_id' => (int)$t['id'], 'external_id' => $t['external_id'],
            'title' => $t['title'], 'decision' => $decision, 'note' => $note, 'decided_by' => $by, 'output' => $t['output'], 'occurred_at' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ch = curl_init((string)$t['callback_url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => env('APP_ENV') === 'testing' ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Awan-Event-Type: ai_task.decision', 'X-Awan-Signature: ' . N8nService::secret()]]);
        $resp = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = $resp === false ? curl_error($ch) : null; curl_close($ch);
        $ok = $http >= 200 && $http < 300;
        ApiLogService::record('out', 'POST', 'n8n/ai-task-decision', $http ?: 0, null, $ok ? null : ($err ? mb_substr($err, 0, 200) : "HTTP $http"));
        if (!$ok) self::event((int)$t['agent_id'], (int)$t['id'], 'Could not notify n8n of the decision (' . ($err ? 'connection error' : "HTTP $http") . '). n8n can still read it with action "get".', 'log');
        return $ok ? 'sent' : 'failed';
    }

    // ------------------------------------------------------------------ hooks used by the inbox's own automations (never throw)
    /** @param bool $updateOnly only move an existing task forward (never create one from a later stage) */
    public static function recordFromSource(string $source, string $externalId, array $task, bool $updateOnly = false): void
    {
        try {
            if (!self::ready()) return;
            $agentId = self::reselect($source);
            if (!$agentId) return; // agent paused or deleted: nothing is recorded
            if ($updateOnly) {
                $st = db()->prepare("SELECT status FROM ai_agent_tasks WHERE agent_id=? AND external_id=?"); $st->execute([$agentId, $externalId]);
                $cur = $st->fetchColumn();
                if ($cur === false || in_array($cur, ['completed', 'failed', 'cancelled'], true)) return; // e.g. the reply already arrived before delivery bookkeeping
            }
            self::upsertTask($agentId, ['external_id' => $externalId] + $task);
        } catch (\Throwable $e) { log_error("ai agent record ($source) failed: " . $e->getMessage()); }
    }

    /** n8n reply sent (or failed): close the conversation's open WhatsApp-AI task, or record a finished one when n8n replied on its own. */
    public static function finishConversationTask(int $convId, string $status, string $replyId, ?string $output, ?string $error, ?string $title = null, ?string $note = null, array $refs = []): void
    {
        try {
            if (!self::ready() || !($agentId = self::reselect('n8n_reply'))) return;
            $st = db()->prepare("SELECT external_id FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $st->execute([$agentId, $convId]);
            $ext = $st->fetchColumn() ?: 'reply:' . $replyId;
            self::upsertTask($agentId, ['external_id' => $ext, 'title' => $title ?? 'AI reply', 'kind' => 'reply', 'status' => $status, 'conversation_id' => $convId,
                'output' => $output, 'error' => $error, 'note' => $note, 'refs' => array_merge([['n8n_reply', $replyId]], $refs)]);
        } catch (\Throwable $e) { log_error('ai agent finish task failed: ' . $e->getMessage()); }
    }

    /** Tasks n8n never answered are closed so "working" stays truthful. */
    public static function closeStale(): void
    {
        try {
            $agentId = self::reselect('n8n_reply');
            if (!$agentId) return;
            $st = db()->prepare("SELECT id, title FROM ai_agent_tasks WHERE agent_id=? AND status IN ('queued','running') AND COALESCE(updated_at,created_at) < NOW() - INTERVAL " . self::STALE_MINUTES . ' MINUTE LIMIT 50');
            $st->execute([$agentId]);
            foreach ($st->fetchAll() as $r) {
                $u = db()->prepare("UPDATE ai_agent_tasks SET status='cancelled', error=?, finished_at=NOW(), updated_at=NOW() WHERE id=? AND status IN ('queued','running')");
                $u->execute([$why = 'No reply from the AI within ' . self::STALE_MINUTES . ' minutes (it may have decided not to answer, or a human took over).', $r['id']]);
                if ($u->rowCount()) self::event($agentId, (int)$r['id'], 'Closed “' . mb_substr($r['title'], 0, 120) . '” — ' . $why, 'cancelled', null, 'cancelled');
            }
        } catch (\Throwable $e) { log_error('ai agent stale close failed: ' . $e->getMessage()); }
    }

    /**
     * A WhatsApp conversation the AI was handling went to a human (AI escalation, customer asked for a person, agent took over / replied).
     * Recorded on the CSR (n8n_reply) agent: its open task for the conversation is closed and an "escalated" event is logged.
     */
    public static function escalated(int $convId, string $reason, ?string $detail = null): void
    {
        try {
            if (!self::ready() || !($agentId = self::reselect('n8n_reply'))) return;
            $any = db()->prepare('SELECT 1 FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? LIMIT 1'); $any->execute([$agentId, $convId]);
            if ($reason !== 'ai_escalated' && !$any->fetchColumn()) return; // the AI never handled this chat: a human replying is not an escalation
            $who = db()->prepare('SELECT ct.name, ct.wa_id FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.id=?'); $who->execute([$convId]);
            $c = $who->fetch() ?: ['name' => null, 'wa_id' => '?'];
            $label = [
                'ai_escalated' => 'The AI escalated the conversation with %s to a human',
                'human_requested' => '%s asked for a person — conversation escalated to a human',
                'agent_takeover' => 'A human agent took over the conversation with %s',
                'agent_reply' => 'A human agent replied to %s — the AI stepped back',
                'handover' => 'Lead %s was handed over to a human agent',
            ][$reason] ?? 'Conversation with %s escalated to a human';
            $msg = sprintf($label, $c['name'] ?: '+' . $c['wa_id']) . ($detail ? ' — “' . mb_strimwidth(trim($detail), 0, 200, '…') . '”' : '');
            $st = db()->prepare("SELECT id FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $st->execute([$agentId, $convId]);
            $taskId = ($v = $st->fetchColumn()) ? (int)$v : null;
            if ($taskId) db()->prepare("UPDATE ai_agent_tasks SET status='cancelled', error=?, finished_at=NOW(), updated_at=NOW(),
                                          duration_ms=TIMESTAMPDIFF(SECOND, COALESCE(started_at, created_at), NOW())*1000 WHERE id=?")->execute(['Escalated to a human', $taskId]);
            else { // no open task: attach to the conversation's latest one, if any
                $st = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? ORDER BY id DESC LIMIT 1'); $st->execute([$agentId, $convId]);
                $taskId = ($v = $st->fetchColumn()) ? (int)$v : null;
            }
            // without a task the event is not tied to a conversation, so it cannot be channel-scoped: keep the customer out of it
            if (!$taskId) $msg = "The AI escalated conversation #$convId to a human" . ($detail ? ' — “' . mb_strimwidth(trim($detail), 0, 200, '…') . '”' : '');
            self::event($agentId, $taskId, $msg, 'escalated', null, 'escalated');
            self::touch($agentId);
        } catch (\Throwable $e) { log_error('ai agent escalation record failed: ' . $e->getMessage()); }
    }

    // ------------------------------------------------------------------ machine API: POST /api/n8n/agent-task
    /** @return array{0:int,1:array} */
    public static function handleApi(array $in): array
    {
        if (!self::ready()) return [503, ['ok' => false, 'error' => 'AI Employees is not set up on this server yet (Dashboard → AI Employees → Set up).']];
        $slug = is_string($in['agent'] ?? null) ? trim($in['agent']) : '';
        $agent = $slug !== '' ? self::findBySlug($slug) : null;
        if (!$agent) return [404, ['ok' => false, 'error' => 'Unknown agent. Use the agent ID shown on its AI Employees page.', 'agents' => array_column(self::agents(), 'slug')]];
        $action = is_string($in['action'] ?? null) ? $in['action'] : 'task';
        $aid = (int)$agent['id'];
        if ($agent['status'] === 'planned') return [409, ['ok' => false, 'error' => 'This AI employee is still a planned role. Activate it on the AI Employees dashboard first.', 'reason' => 'planned']];

        if ($action === 'heartbeat') { self::touch($aid); return [200, ['ok' => true, 'agent' => $slug, 'status' => $agent['status']]]; }

        $ext = is_scalar($in['external_id'] ?? null) ? trim((string)$in['external_id']) : '';
        if ($ext !== '' && !preg_match('/^[A-Za-z0-9._:\-]{1,100}$/', $ext)) return [422, ['ok' => false, 'error' => 'external_id: 1–100 letters, digits, . _ : -']];

        if ($action === 'get') {
            if ($ext === '') return [422, ['ok' => false, 'error' => 'external_id is required for action "get"']];
            $st = db()->prepare('SELECT id,status,progress,decision,decision_note,decided_at FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$aid, $ext]);
            $t = $st->fetch();
            return $t ? [200, ['ok' => true, 'task' => ['id' => (int)$t['id'], 'status' => $t['status'], 'progress' => $t['progress'] === null ? null : (int)$t['progress'], 'decision' => $t['decision'], 'decision_note' => $t['decision_note'], 'decided_at' => $t['decided_at']]]]
                      : [404, ['ok' => false, 'error' => 'Task not found']];
        }

        if ($action === 'log') {
            $msg = trim((string)($in['message'] ?? ''));
            if ($msg === '') return [422, ['ok' => false, 'error' => 'message is required']];
            $taskId = null;
            if ($ext !== '') { $st = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$aid, $ext]); $taskId = ($v = $st->fetchColumn()) ? (int)$v : null; }
            $to = !empty($in['to_agent']) && is_string($in['to_agent']) ? self::findBySlug($in['to_agent']) : null;
            $kind = $to ? 'handoff' : (in_array($in['event'] ?? null, ['response', 'escalated', 'error', 'log'], true) ? $in['event'] : 'log');
            $tStatus = null;
            if ($taskId) { $s3 = db()->prepare('SELECT status FROM ai_agent_tasks WHERE id=?'); $s3->execute([$taskId]); $tStatus = $s3->fetchColumn() ?: null; }
            self::event($aid, $taskId, $msg, $kind, $to ? (int)$to['id'] : null, $kind === 'escalated' ? 'escalated' : $tStatus);
            self::touch($aid);
            return [200, ['ok' => true]];
        }

        if ($action !== 'task') return [422, ['ok' => false, 'error' => 'Unknown action. Use task, log, get or heartbeat.']];
        if ($agent['status'] === 'paused') return [409, ['ok' => false, 'error' => 'This AI employee is paused on the dashboard.', 'reason' => 'paused']];
        if ($ext === '') return [422, ['ok' => false, 'error' => 'external_id is required (your own id for this task, e.g. the n8n execution id)']];
        $status = (string)($in['status'] ?? 'running');
        if (!in_array($status, self::STATUSES, true)) return [422, ['ok' => false, 'error' => 'status must be one of: ' . implode(', ', self::STATUSES)]];
        $title = trim((string)($in['title'] ?? ''));
        $st = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$aid, $ext]);
        $exists = (bool)$st->fetchColumn();
        if (!$exists && $title === '') return [422, ['ok' => false, 'error' => 'title is required for a new task']];
        $parent = null;
        if (!empty($in['parent']) && is_array($in['parent'])) { // delegation: {agent, external_id} of the task that handed this work over
            $pa = self::findBySlug((string)($in['parent']['agent'] ?? ''));
            if ($pa) { $s2 = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $s2->execute([(int)$pa['id'], (string)($in['parent']['external_id'] ?? '')]); $parent = ($v = $s2->fetchColumn()) ? ['id' => (int)$v, 'agent' => $pa] : null; }
        }
        $conv = isset($in['conversation_id']) ? (int)$in['conversation_id'] : null;
        if ($conv) { $c = db()->prepare('SELECT id FROM conversations WHERE id=?'); $c->execute([$conv]); if (!$c->fetchColumn()) $conv = null; }
        $out = $in['output'] ?? null;
        if (is_array($out)) $out = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $refs = [['external', $ext]];
        foreach (['execution_id' => 'n8n_execution', 'workflow_id' => 'n8n_workflow'] as $k => $sys) {
            if (!isset($in[$k]) || !is_scalar($in[$k]) || (string)$in[$k] === '') continue;
            if (!preg_match('/^[A-Za-z0-9._:\-]{1,150}$/', (string)$in[$k])) return [422, ['ok' => false, 'error' => "$k: 1–150 letters, digits, . _ : -"]];
            $refs[] = [$sys, (string)$in[$k]];
        }
        $id = self::upsertTask($aid, array_filter([
            'external_id' => $ext, 'refs' => $refs, 'title' => $title !== '' ? $title : null, 'kind' => is_string($in['kind'] ?? null) ? preg_replace('/[^a-z0-9_ -]/i', '', $in['kind']) : null,
            'status' => $status, 'progress' => isset($in['progress']) ? (int)$in['progress'] : null, 'conversation_id' => $conv,
            'input' => is_scalar($in['input'] ?? null) ? (string)$in['input'] : null, 'output' => is_scalar($out) ? (string)$out : null,
            'error' => is_scalar($in['error'] ?? null) ? (string)$in['error'] : null, 'parent_task_id' => $parent['id'] ?? null,
            'duration_ms' => isset($in['duration_ms']) ? (int)$in['duration_ms'] : null,
        ], fn($v) => $v !== null));
        if ($parent && !$exists) self::event((int)$parent['agent']['id'], $parent['id'], $parent['agent']['name'] . ' handed “' . mb_substr($title, 0, 120) . '” to ' . $agent['name'], 'handoff', $aid);
        return [200, ['ok' => true, 'task_id' => $id, 'created' => !$exists]];
    }

    // ------------------------------------------------------------------ dashboard data
    /** Per agent: current task, counts, success rate, average duration, last execution, connection. */
    public static function overview(): array
    {
        self::closeStale();
        $agents = self::agents();
        $stats = [];
        foreach (db()->query("SELECT agent_id,
                    SUM(created_at >= CURDATE()) AS today,
                    SUM(status='completed' AND finished_at >= NOW() - INTERVAL 7 DAY) AS ok7,
                    SUM(status='failed' AND finished_at >= NOW() - INTERVAL 7 DAY) AS fail7,
                    SUM(status='completed' AND finished_at >= CURDATE()) AS ok_today,
                    SUM(status='failed' AND finished_at >= CURDATE()) AS fail_today,
                    SUM(status='completed') AS ok_total, SUM(status='failed') AS fail_total,
                    SUM(status IN ('queued')) AS queued, SUM(status='running') AS running, SUM(status='needs_approval') AS approval,
                    AVG(CASE WHEN status='completed' AND finished_at >= NOW() - INTERVAL 7 DAY THEN duration_ms END) AS avg_ms,
                    MAX(COALESCE(finished_at, started_at, created_at)) AS last_run
                  FROM ai_agent_tasks GROUP BY agent_id") as $r) $stats[(int)$r['agent_id']] = $r;
        $cur = [];
        foreach (db()->query("SELECT t.* FROM ai_agent_tasks t JOIN (SELECT t0.agent_id, MAX(t0.id) id FROM ai_agent_tasks t0 LEFT JOIN conversations c0 ON c0.id=t0.conversation_id WHERE t0.status IN ('running','queued')" . self::scopeSql('t0', 'c0') . " GROUP BY t0.agent_id) x ON x.id=t.id") as $r) $cur[(int)$r['agent_id']] = $r;
        $wait = [];
        foreach (db()->query("SELECT t.* FROM ai_agent_tasks t JOIN (SELECT t0.agent_id, MAX(t0.id) id FROM ai_agent_tasks t0 LEFT JOIN conversations c0 ON c0.id=t0.conversation_id WHERE t0.status='needs_approval'" . self::scopeSql('t0', 'c0') . " GROUP BY t0.agent_id) x ON x.id=t.id") as $r) $wait[(int)$r['agent_id']] = $r;
        $last = [];
        foreach (db()->query("SELECT t.agent_id, t.status, t.title FROM ai_agent_tasks t JOIN (SELECT t0.agent_id, MAX(t0.id) id FROM ai_agent_tasks t0 LEFT JOIN conversations c0 ON c0.id=t0.conversation_id WHERE t0.status IN ('completed','failed','cancelled')" . self::scopeSql('t0', 'c0') . " GROUP BY t0.agent_id) x ON x.id=t.id") as $r) $last[(int)$r['agent_id']] = $r;

        $n8n = N8nService::configured();
        $lockedDepts = array_column(array_filter(self::departments(), fn($d) => $d['locked']), 'name');
        foreach ($agents as &$a) {
            $a['dept_locked'] = in_array($a['department'], $lockedDepts, true);
            $s = $stats[(int)$a['id']] ?? [];
            $ok = (int)($s['ok7'] ?? 0); $fail = (int)($s['fail7'] ?? 0);
            $a['stats'] = ['today' => (int)($s['today'] ?? 0), 'ok_today' => (int)($s['ok_today'] ?? 0), 'fail_today' => (int)($s['fail_today'] ?? 0), 'ok7' => $ok, 'fail7' => $fail,
                'ok_total' => (int)($s['ok_total'] ?? 0), 'fail_total' => (int)($s['fail_total'] ?? 0),
                'rate' => $ok + $fail ? (int)round($ok * 100 / ($ok + $fail)) : null, 'avg_ms' => isset($s['avg_ms']) ? (int)$s['avg_ms'] : null,
                'queued' => (int)($s['queued'] ?? 0), 'running' => (int)($s['running'] ?? 0), 'approval' => (int)($s['approval'] ?? 0)];
            $a['last_run'] = $s['last_run'] ?? null;
            $a['last_active'] = max((string)($s['last_run'] ?? ''), (string)($a['last_seen_at'] ?? '')) ?: null; // last task activity or last heartbeat
            $a['current'] = $cur[(int)$a['id']] ?? null;
            $a['last'] = $last[(int)$a['id']] ?? null;
            $a['waiting'] = $wait[(int)$a['id']] ?? null;
            $a['state'] = $a['status'] === 'planned' ? 'planned' : ($a['status'] === 'paused' ? 'paused' : ($a['current'] && $a['current']['status'] === 'running' ? 'working'
                : ($a['waiting'] ? 'approval' : ($a['current'] ? 'queued' : ($a['last'] && $a['last']['status'] === 'failed' ? 'error' : 'idle')))));
            $a['connection'] = self::connection($a, $n8n);
        }
        return $agents;
    }

    /** [state ok|warn|bad|off, label] */
    public static function connection(array $a, ?bool $n8n = null): array
    {
        if ($a['status'] === 'planned') return ['off', 'Not connected'];
        if ($a['status'] === 'paused') return ['off', 'Paused'];
        $n8n ??= N8nService::configured();
        return match ($a['source']) {
            'n8n_reply' => !$n8n ? ['bad', 'n8n not configured'] : (array_filter(N8nService::channelModes(), fn($m) => $m === 'ai') ? ['ok', 'Connected to n8n'] : ['warn', 'No number set to AI']),
            'rules' => \App\Models\Setting::get('automation_enabled') !== '1' ? ['warn', 'Automation switched off'] : (array_filter(N8nService::channelModes(), fn($m) => $m === 'rules') ? ['ok', 'Built in · active'] : ['warn', 'No number set to Rules']),
            'lead_followup' => \App\Models\Setting::get('lead_ai_enabled', '0') === '1' ? ['ok', 'Built in · active'] : ['warn', 'Switched off in EduPortal'],
            default => $a['last_seen_at'] && strtotime((string)$a['last_seen_at']) > time() - 86400 ? ['ok', 'Reporting'] : ($a['last_seen_at'] ? ['warn', 'Quiet for over a day'] : ['off', 'Waiting for first report']),
        };
    }

    /** Tasks for the board / history. */
    /**
     * Channel scope for the signed-in user, the same rule as the inbox (allowed_channel_ids): a task linked to a WhatsApp conversation
     * on a number the user may not access is invisible to them — list, count, detail, activity and agent cards alike.
     * Tasks without a conversation (n8n content work etc.) are not channel-bound. No signed-in user (CLI / machine API) = no scope.
     * @param string $t task alias  @param string $cv conversations alias (must be LEFT JOINed on t.conversation_id)
     */
    public static function scopeSql(string $t = 't', string $cv = 'cv'): string
    {
        if (!function_exists('auth_user') || !auth_user()) return '';
        $allowed = allowed_channel_ids();
        if ($allowed === null) return '';
        return $allowed ? " AND ($t.conversation_id IS NULL OR $cv.channel_id IN (" . implode(',', array_map('intval', $allowed)) . '))' : " AND $t.conversation_id IS NULL";
    }

    /** Is this task visible to the signed-in user (channel scope)? */
    public static function taskVisible(int $taskId): bool
    {
        $st = db()->prepare('SELECT 1 FROM ai_agent_tasks t LEFT JOIN conversations cv ON cv.id=t.conversation_id WHERE t.id=?' . self::scopeSql()); $st->execute([$taskId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Task filters shared by the board, the Tasks page and the agent history:
     *   agent_id, status (list), q (title / input / result / error / customer), department, from / to (Y-m-d, by created date).
     * @return array{0:string,1:array} WHERE clause + params (aliases: t = task, a = agent, ct = contact)
     */
    private static function taskWhere(array $f): array
    {
        $w = ['1=1']; $a = [];
        if (!empty($f['agent_id'])) { $w[] = 't.agent_id=?'; $a[] = (int)$f['agent_id']; }
        if (!empty($f['status'])) { $list = array_values(array_intersect((array)$f['status'], self::STATUSES)); if ($list) { $w[] = 't.status IN (' . implode(',', array_fill(0, count($list), '?')) . ')'; array_push($a, ...$list); } }
        if (!empty($f['department'])) { $w[] = 'a.department=?'; $a[] = (string)$f['department']; }
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            if (!empty($f[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f[$k])) { $w[] = "t.created_at $op ?"; $a[] = $k === 'to' ? date('Y-m-d', strtotime($f[$k] . ' +1 day')) : $f[$k]; }
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%'; // LIKE wildcards in the search are literal
            $w[] = '(t.title LIKE ? OR t.input_summary LIKE ? OR t.output LIKE ? OR t.error LIKE ? OR ct.name LIKE ? OR ct.wa_id LIKE ? OR t.external_id LIKE ?)';
            array_push($a, $like, $like, $like, $like, $like, $like, $like);
        }
        return [implode(' AND ', $w) . self::scopeSql(), $a];
    }

    private const TASK_FROM = 'FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id LEFT JOIN conversations cv ON cv.id=t.conversation_id LEFT JOIN contacts ct ON ct.id=cv.contact_id';

    public static function tasks(array $f = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $args] = self::taskWhere($f);
        $st = db()->prepare("SELECT t.*, a.name AS agent_name, a.icon, a.color, a.slug, a.department, a.source AS agent_source, ct.name AS contact_name, ct.wa_id, p.title AS parent_title, pa.name AS parent_agent
                             " . self::TASK_FROM . "
                             LEFT JOIN ai_agent_tasks p ON p.id=t.parent_task_id LEFT JOIN ai_agents pa ON pa.id=p.agent_id
                             WHERE $where ORDER BY COALESCE(t.updated_at, t.created_at) DESC, t.id DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset));
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function countTasks(array $f = []): int
    {
        [$where, $args] = self::taskWhere($f);
        $st = db()->prepare('SELECT COUNT(*) ' . self::TASK_FROM . " WHERE $where"); $st->execute($args);
        return (int)$st->fetchColumn();
    }

    /** Dashboard headline numbers, straight from the agents and tasks tables (n8n reports + built-in automations). */
    public static function summary(): array
    {
        $a = db()->query("SELECT COUNT(*) total, COALESCE(SUM(status='active'),0) active, COALESCE(SUM(status='paused'),0) paused, COALESCE(SUM(status='planned'),0) planned FROM ai_agents")->fetch();
        $t = db()->query("SELECT COALESCE(SUM(status='running'),0) running, COALESCE(SUM(status='completed'),0) completed,
                                 COALESCE(SUM(status IN ('queued','needs_approval')),0) pending, COALESCE(SUM(status='queued'),0) queued,
                                 COALESCE(SUM(status='needs_approval'),0) approval, COALESCE(SUM(status='failed'),0) failed,
                                 COALESCE(SUM(status='completed' AND finished_at >= CURDATE()),0) completed_today,
                                 COALESCE(SUM(status='failed' AND finished_at >= CURDATE()),0) failed_today,
                                 COALESCE(SUM(status='completed' AND finished_at >= NOW() - INTERVAL 7 DAY),0) ok7,
                                 COALESCE(SUM(status='failed' AND finished_at >= NOW() - INTERVAL 7 DAY),0) fail7
                          FROM ai_agent_tasks")->fetch();
        $out = array_map('intval', ['agents' => $a['total'], 'active' => $a['active'], 'paused' => $a['paused'], 'planned' => $a['planned']] + $t);
        $out['rate7'] = $out['ok7'] + $out['fail7'] ? (int)round($out['ok7'] * 100 / ($out['ok7'] + $out['fail7'])) : null;
        $w = db()->query("SELECT COUNT(DISTINCT agent_id) FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE t.status='running' AND a.status='active'");
        $out['working_agents'] = (int)$w->fetchColumn();
        return $out;
    }


    public static function events(int $limit = 25, ?int $agentId = null): array
    {
        $st = db()->prepare('SELECT e.*, a.name AS agent_name, a.icon, a.color, a.source, ta.name AS to_name, ta.color AS to_color, t.title AS task_title, t.status AS task_status, t.conversation_id
                             FROM ai_agent_events e JOIN ai_agents a ON a.id=e.agent_id
                             LEFT JOIN ai_agents ta ON ta.id=e.to_agent_id LEFT JOIN ai_agent_tasks t ON t.id=e.task_id LEFT JOIN conversations cv ON cv.id=t.conversation_id
                             WHERE 1=1' . ($agentId ? ' AND (e.agent_id=? OR e.to_agent_id=?)' : '') . self::scopeSql() . ' ORDER BY e.id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute($agentId ? [$agentId, $agentId] : []);
        return $st->fetchAll();
    }

    /** Last 7 days: completed / failed per day (optionally one agent). */
    public static function daily(?int $agentId = null): array
    {
        $out = [];
        for ($i = 6; $i >= 0; $i--) $out[date('Y-m-d', strtotime("-$i day"))] = ['ok' => 0, 'fail' => 0];
        $st = db()->prepare("SELECT DATE(finished_at) d, SUM(status='completed') ok, SUM(status='failed') fail FROM ai_agent_tasks
                             WHERE finished_at >= CURDATE() - INTERVAL 6 DAY" . ($agentId ? ' AND agent_id=?' : '') . ' GROUP BY DATE(finished_at)');
        $st->execute($agentId ? [$agentId] : []);
        foreach ($st->fetchAll() as $r) if (isset($out[$r['d']])) $out[$r['d']] = ['ok' => (int)$r['ok'], 'fail' => (int)$r['fail']];
        return $out;
    }
}
