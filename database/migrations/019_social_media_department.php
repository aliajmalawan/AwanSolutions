<?php
/**
 * 019 — AI departments + the PLANNED Social Media AI department. ADDITIVE ONLY. Requires 017 + 018.
 *
 *   ai_departments   the AI organisation: Customer Support, Sales, Marketing, Social Media, Engineering.
 *                    `requires` names an integration the department cannot work without (social_media). While that integration is not
 *                    built (App\Services\SocialMediaService::enabled() === false) the department is locked: its agents stay planned
 *                    and cannot be activated from the dashboard.
 *   social_accounts  FUTURE: one row per connected Instagram / LinkedIn / TikTok account. Stays EMPTY in this phase — nothing can
 *                    create a row yet, and no access token is ever stored here (credential_ref will point to the encrypted
 *                    credentials store when the integration is built).
 *   social_posts     FUTURE: the content calendar. One row per planned piece of content and its approval / scheduling state:
 *                    idea → draft → needs_approval → approved → scheduled → published | failed | cancelled.
 *                    Repurposed content points to its source (source_post_id); approvals reuse ai_agent_tasks (task_id).
 *                    Stays EMPTY in this phase — nothing schedules or publishes.
 *
 * The Social Media department's agents (planned): Social Media Manager, AI Content Creator, Content Repurposing AI, DM Automation Agent.
 * ROLLBACK (manual): database/rollback/019_social_media_department_down.sql
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_departments` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `slug` varchar(40) NOT NULL,
        `name` varchar(80) NOT NULL,
        `description` varchar(500) DEFAULT NULL,
        `icon` varchar(40) NOT NULL DEFAULT 'fa-sitemap',
        `color` char(7) NOT NULL DEFAULT '#2563EB',
        `requires` varchar(30) DEFAULT NULL,
        `sort` int(11) NOT NULL DEFAULT 100,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ai_dept_slug` (`slug`),
        UNIQUE KEY `uq_ai_dept_name` (`name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `social_accounts` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `platform` varchar(20) NOT NULL,
        `handle` varchar(100) NOT NULL,
        `display_name` varchar(150) DEFAULT NULL,
        `status` varchar(20) NOT NULL DEFAULT 'planned',
        `credential_ref` varchar(100) DEFAULT NULL,
        `capabilities` varchar(255) DEFAULT NULL,
        `last_sync_at` datetime DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_social_account` (`platform`,`handle`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `social_posts` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `calendar_month` char(7) NOT NULL,
        `title` varchar(200) NOT NULL,
        `content_type` varchar(20) NOT NULL DEFAULT 'post',
        `platforms` varchar(100) NOT NULL DEFAULT '',
        `caption` text DEFAULT NULL,
        `media_brief` text DEFAULT NULL,
        `status` varchar(20) NOT NULL DEFAULT 'idea',
        `scheduled_at` datetime DEFAULT NULL,
        `published_at` datetime DEFAULT NULL,
        `source_post_id` bigint(20) DEFAULT NULL,
        `agent_id` int(11) DEFAULT NULL,
        `task_id` bigint(20) DEFAULT NULL,
        `external_refs` text DEFAULT NULL,
        `error` varchar(500) DEFAULT NULL,
        `created_by` int(11) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_social_post_month` (`calendar_month`,`scheduled_at`),
        KEY `idx_social_post_status` (`status`,`scheduled_at`),
        KEY `idx_social_post_source` (`source_post_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $d = $pdo->prepare('INSERT IGNORE INTO ai_departments (slug,name,description,icon,color,requires,sort,created_at) VALUES (?,?,?,?,?,?,?,NOW())');
    foreach ([
        ['customer-support', 'Customer Support', 'Answers customers on WhatsApp, troubleshoots and escalates to people.', 'fa-headset', '#16A34A', null, 10],
        ['sales', 'Sales', 'Turns enquiries and leads into admissions.', 'fa-handshake', '#0EA5E9', null, 20],
        ['marketing', 'Marketing', 'Campaign planning, copy and research.', 'fa-bullhorn', '#E7A410', null, 30],
        ['social-media', 'Social Media', 'Instagram, LinkedIn and TikTok automation, content calendars, repurposing, approvals, scheduling and DMs.', 'fa-share-nodes', '#DB2777', 'social_media', 40],
        ['engineering', 'Engineering', 'Builds, tests, secures and designs the software.', 'fa-code', '#2563EB', null, 50],
    ] as $row) $d->execute($row);

    // the social roles move into their own department (only while the owner has not changed them)
    $pdo->exec("UPDATE ai_agents SET department='Social Media' WHERE slug IN ('social-media-manager','ai-content-creator') AND department='Marketing'");
    $pdo->prepare("UPDATE ai_agents SET role='Runs the monthly content calendar, approvals and scheduling', responsibilities=? WHERE slug='social-media-manager' AND role='Plans and schedules social posts'")
        ->execute(["Monthly content calendars\nContent approval and scheduling\nInstagram, LinkedIn and TikTok publishing\nReport reach and engagement"]);
    $pdo->prepare("UPDATE ai_agents SET responsibilities=? WHERE slug='ai-content-creator' AND role='Writes posts, captions and graphics briefs'")
        ->execute(["Write posts, captions and scripts\nCreate design and video briefs\nAdapt content to each platform\nSend drafts for approval"]);
    $a = $pdo->prepare("INSERT IGNORE INTO ai_agents (slug,name,role,department,responsibilities,icon,color,model,platform,status,sort,created_at) VALUES (?,?,?,'Social Media',?,?,?,NULL,'n8n','planned',?,NOW())");
    $a->execute(['content-repurposing-ai', 'Content Repurposing AI', 'Turns one piece of content into many', "Turn a video or article into posts, reels and carousels\nResize and re-caption for each platform\nLink every version to its source", 'fa-recycle', '#9333EA', 235]);
    $a->execute(['dm-automation-agent', 'DM Automation Agent', 'Answers Instagram, LinkedIn and TikTok DMs', "Reply to common DM questions\nCapture leads from DMs\nHand conversations to a person when needed", 'fa-comment-dots', '#E11D48', 236]);
};
