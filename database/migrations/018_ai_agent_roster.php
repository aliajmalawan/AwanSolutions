<?php
/**
 * 018 — AI Employees roster. ADDITIVE: one nullable column + data. Requires 017.
 *
 *   ai_agents.department   e.g. "Customer Support", shown on every profile card.
 *   ai_agent_tasks.progress  now NULL = "no percentage reported" (the dashboard then shows the real execution state instead of a number);
 *                          the built-in WhatsApp AI tasks never had a real percentage, so their old placeholder values are cleared.
 *   ai_agent_events.status the task's execution status at the moment of the event (received / started / response / completed / escalated / error …).
 *   ai_agents.status       now also 'planned': a role on the roadmap. Planned agents are never counted as active,
 *                          never shown as connected, and /api/n8n/agent-task refuses their reports until the owner activates them.
 *
 *   - the built-in n8n WhatsApp agent becomes the "CSR Agent" (Customer Support · Claude · n8n) — only while it still has the
 *     name it was installed with, so an owner's own edits are kept;
 *   - the built-in EduPortal follow-up automation becomes the "Follow-up Agent" (same rule);
 *   - the future roles are added as planned (INSERT IGNORE on slug: re-running never duplicates or overwrites).
 *
 * ROLLBACK (manual): database/rollback/018_ai_agent_roster_down.sql
 */
return static function (PDO $pdo): void {
    $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_agents' AND COLUMN_NAME='department'")->fetchColumn();
    if (!$has) $pdo->exec("ALTER TABLE ai_agents ADD COLUMN `department` varchar(80) DEFAULT NULL AFTER `role`");
    $col = fn(string $t, string $c) => $pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' AND COLUMN_NAME='$c'")->fetchColumn();
    if ($col('ai_agent_tasks', 'progress') === 'NO') {
        $pdo->exec("ALTER TABLE ai_agent_tasks MODIFY `progress` tinyint(3) unsigned DEFAULT NULL");
        $pdo->exec("UPDATE ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id SET t.progress=NULL WHERE a.source IN ('n8n_reply','rules','lead_followup')");
    }
    if ($col('ai_agent_events', 'status') === false) $pdo->exec("ALTER TABLE ai_agent_events ADD COLUMN `status` varchar(20) DEFAULT NULL AFTER `kind`");

    $pdo->prepare("UPDATE ai_agents SET name='CSR Agent', role='Customer service representative', department='Customer Support', model=COALESCE(model,'Claude'),
                          icon='fa-headset', description=?, responsibilities=?, updated_at=NOW() WHERE source='n8n_reply' AND name='WhatsApp AI Agent'")
        ->execute(['Answers customers on WhatsApp numbers set to "AI (n8n)" through your n8n workflow, and hands over to a human when needed.',
            "Customer queries\nWhatsApp support\nBasic troubleshooting\nCustomer follow-ups\nEscalation to human agents"]);
    $pdo->exec("UPDATE ai_agents SET name='Follow-up Agent', department='Sales', updated_at=NOW() WHERE source='lead_followup' AND name='Lead Follow-up Agent'");
    $pdo->exec("UPDATE ai_agents SET department='Customer Support' WHERE source IN ('n8n_reply','rules') AND department IS NULL");
    $pdo->exec("UPDATE ai_agents SET department='Sales' WHERE source='lead_followup' AND department IS NULL");

    $seed = $pdo->prepare("INSERT IGNORE INTO ai_agents (slug,name,role,department,description,responsibilities,icon,color,model,platform,status,sort,created_at) VALUES (?,?,?,?,?,?,?,?,NULL,'n8n','planned',?,NOW())");
    foreach ([
        ['sales-agent', 'Sales Agent', 'Converts enquiries into admissions', 'Sales', "Qualify new leads\nShare courses, fees and offers\nBook calls and campus visits\nHand hot leads to the sales team", 'fa-handshake', '#0EA5E9', 210],
        ['social-media-manager', 'Social Media Manager', 'Plans and schedules social posts', 'Marketing', "Weekly content calendar\nSchedule posts across platforms\nReply to comments and DMs\nReport reach and engagement", 'fa-hashtag', '#DB2777', 220],
        ['ai-content-creator', 'AI Content Creator', 'Writes posts, captions and graphics briefs', 'Marketing', "Write captions and blog posts\nCreate design briefs and visuals\nRepurpose content for each platform\nSend drafts for approval", 'fa-pen-nib', '#7C3AED', 230],
        ['software-developer', 'Software Developer', 'Builds and fixes features', 'Engineering', "Implement features from tickets\nFix reported bugs\nWrite tests for every change\nOpen pull requests for review", 'fa-code', '#2563EB', 240],
        ['qa-engineer', 'QA Engineer', 'Tests every release', 'Engineering', "Write and run test plans\nRegression-test each release\nReport bugs with clear steps\nVerify fixes before release", 'fa-vial-circle-check', '#059669', 250],
        ['security-reviewer', 'Security Reviewer', 'Reviews code and settings for security', 'Engineering', "Review changes for vulnerabilities\nCheck secrets and permissions\nTrack dependency advisories\nReport risks with fixes", 'fa-shield-halved', '#DC2626', 260],
        ['software-architect', 'Software Architect', 'Designs the system and plans the work', 'Engineering', "Design features and data models\nBreak work into tasks for the team\nReview technical decisions\nKeep the architecture documented", 'fa-sitemap', '#475569', 270],
    ] as [$slug, $name, $role, $dept, $resp, $icon, $color, $sort]) {
        $seed->execute([$slug, $name, $role, $dept, null, $resp, $icon, $color, $sort]);
    }
};
