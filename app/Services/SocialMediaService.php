<?php
namespace App\Services;

/**
 * Social Media AI department — PLANNED (migration 019). Architecture only in this phase.
 *
 *   What exists now:  the department, its planned agents, the platform / capability / workflow definitions below,
 *                     and two empty tables (social_accounts, social_posts) the future integration will use.
 *   What does NOT:    connecting accounts, storing platform tokens, scheduling, publishing or sending DMs.
 *                     Every such entry point below throws SocialMediaDisabled — there is no setting or .env switch that
 *                     turns it on; enabling it means shipping the integration code and changing ENABLED in a reviewed release.
 *
 * How it will plug in (see docs/SOCIAL_MEDIA_DEPARTMENT.md):
 *   - agents run in n8n and report through POST /api/n8n/agent-task like every other AI employee;
 *   - content waits for a person through the existing approval flow (task status needs_approval → Approve / Reject);
 *   - approved content becomes a social_posts row (status approved → scheduled), and a publisher worker posts it;
 *   - DMs arrive through each platform's webhook and are answered by the DM Automation Agent, handing over to people like WhatsApp does.
 */
final class SocialMediaService
{
    /** The integration is not built. Changing this is a code change, not a configuration change. */
    public const ENABLED = false;

    /** platform => [label, brand icon, colour, what the integration will do there] */
    public const PLATFORMS = [
        'instagram' => ['Instagram', 'fa-instagram', '#E1306C', ['Posts, carousels and reels', 'Stories', 'DM replies', 'Comment replies', 'Insights']],
        'linkedin' => ['LinkedIn', 'fa-linkedin', '#0A66C2', ['Company page posts', 'Articles and documents', 'Comment replies', 'Page analytics']],
        'tiktok' => ['TikTok', 'fa-tiktok', '#111111', ['Video posts', 'Captions and hashtags', 'Comment replies', 'Video analytics']],
    ];

    /** capability => [label, description, owner agent slug, needs] — the roadmap shown on the department page */
    public const CAPABILITIES = [
        'automation' => ['Social media automation', 'One pipeline from idea to published post across all platforms.', 'social-media-manager', 'n8n workflows + platform APIs'],
        'instagram' => ['Instagram automation', 'Publish posts, carousels, reels and stories; reply to comments.', 'social-media-manager', 'Instagram Graph API (Meta app review)'],
        'linkedin' => ['LinkedIn automation', 'Publish company page posts and documents; reply to comments.', 'social-media-manager', 'LinkedIn Community Management API'],
        'tiktok' => ['TikTok automation', 'Upload videos with captions and hashtags.', 'social-media-manager', 'TikTok Content Posting API (audit)'],
        'repurposing' => ['Content repurposing AI', 'Turn one video or article into platform-sized posts, linked to the source.', 'content-repurposing-ai', 'n8n + AI model'],
        'manager' => ['AI social media manager', 'Owns the calendar, approvals, schedule and weekly report.', 'social-media-manager', 'n8n + AI model'],
        'creator' => ['AI content creator', 'Writes captions, scripts and design briefs; sends drafts for approval.', 'ai-content-creator', 'n8n + AI model'],
        'dm' => ['DM automation', 'Answer Instagram, LinkedIn and TikTok DMs; hand over to people.', 'dm-automation-agent', 'Platform messaging webhooks'],
        'calendar' => ['Monthly content calendars', 'Plan a month of content per platform before anything is written.', 'social-media-manager', 'social_posts table (ready)'],
        'approval' => ['Content approval and scheduling', 'Nothing is published without a person approving it; approved posts get a time slot.', 'social-media-manager', 'Approval flow (ready) + publisher worker'],
    ];

    /** the content workflow, in order: [label, icon, owner agent slug, what happens] */
    public const WORKFLOW = [
        ['Plan the month', 'fa-calendar-days', 'social-media-manager', 'Monthly calendar per platform'],
        ['Create', 'fa-pen-nib', 'ai-content-creator', 'Captions, scripts, design briefs'],
        ['Repurpose', 'fa-recycle', 'content-repurposing-ai', 'One source → many formats'],
        ['Approve', 'fa-user-check', null, 'A person approves or sends back'],
        ['Schedule', 'fa-clock', 'social-media-manager', 'Approved posts get a time slot'],
        ['Publish', 'fa-paper-plane', 'social-media-manager', 'Posted to the connected account'],
        ['Engage', 'fa-comment-dots', 'dm-automation-agent', 'DMs and comments answered'],
    ];

    /** social_posts.status, in order */
    public const POST_STATUSES = ['idea', 'draft', 'needs_approval', 'approved', 'scheduled', 'published', 'failed', 'cancelled'];
    public const CONTENT_TYPES = ['post', 'carousel', 'reel', 'story', 'video', 'article', 'document'];

    public static function enabled(): bool { return self::ENABLED; }

    /** @throws SocialMediaDisabled always in this phase */
    public static function connectAccount(string $platform, array $credentials): never { self::refuse('connect a ' . (self::PLATFORMS[$platform][0] ?? $platform) . ' account'); }
    /** @throws SocialMediaDisabled always in this phase */
    public static function publish(int $postId): never { self::refuse('publish content'); }
    /** @throws SocialMediaDisabled always in this phase */
    public static function schedule(int $postId, string $at): never { self::refuse('schedule content'); }
    /** @throws SocialMediaDisabled always in this phase */
    public static function sendDm(string $platform, string $to, string $text): never { self::refuse('send a DM'); }

    private static function refuse(string $what): never
    {
        throw new SocialMediaDisabled("The Social Media AI department is planned: it cannot $what yet. No social account is connected and nothing is published until the integration is built.");
    }

    /** Read-only view of the (future) calendar for one month: [Y-m-d => posts]. Empty in this phase. */
    public static function calendar(string $month): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
        $out = [];
        try {
            $st = db()->prepare('SELECT id,title,content_type,platforms,status,scheduled_at FROM social_posts WHERE calendar_month=? ORDER BY scheduled_at, id');
            $st->execute([$month]);
            foreach ($st->fetchAll() as $p) $out[$p['scheduled_at'] ? substr($p['scheduled_at'], 0, 10) : 'unscheduled'][] = $p;
        } catch (\Throwable) { /* tables not installed yet */ }
        return $out;
    }

    public static function counts(): array
    {
        try {
            return ['accounts' => (int)db()->query('SELECT COUNT(*) FROM social_accounts')->fetchColumn(), 'posts' => (int)db()->query('SELECT COUNT(*) FROM social_posts')->fetchColumn()];
        } catch (\Throwable) { return ['accounts' => 0, 'posts' => 0]; }
    }
}

final class SocialMediaDisabled extends \RuntimeException {}
