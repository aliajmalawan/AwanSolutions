# Social Media AI department — architecture (planned)

Status: **planned**. This phase sets up the structure only. Nothing in the code connects a social account, stores a platform token, schedules, publishes or sends a DM. `App\Services\SocialMediaService::ENABLED` is `false`. Every entry point that would act on a platform throws `SocialMediaDisabled`. No setting or `.env` value can change this. Turning it on takes a reviewed release that ships the integration.

## What exists now

| Piece | Where | State |
|---|---|---|
| Department "Social Media" (`requires = social_media`) | `ai_departments` (migration 019) | Locked: shows as *Planned* |
| Social Media Manager, AI Content Creator, Content Repurposing AI, DM Automation Agent | `ai_agents`, `department = 'Social Media'` | `planned`, cannot be activated while the department is locked |
| Platforms (Instagram, LinkedIn, TikTok), capabilities, content workflow | `SocialMediaService::PLATFORMS / CAPABILITIES / WORKFLOW` | Definitions only |
| Account store | `social_accounts` | Empty table. There is no token column; `credential_ref` will point to the encrypted credentials store |
| Content calendar + approval/scheduling state | `social_posts` | Empty table |
| Department page | `/ai-employees/department?slug=social-media` | Read-only: team, platforms ("Not connected"), workflow, roadmap, empty calendar |

Guards:

- `AiAgentService::departmentLocked()` is true for this department while `SocialMediaService::enabled()` is false.
- While it is locked, `/ai-employees/toggle` refuses to activate the department's agents, and `/ai-employees/save` refuses any status other than *Planned*.
- `/api/n8n/agent-task` already refuses reports from planned agents with HTTP 409 and `reason: planned`.

## Capabilities and owners

| Capability | Owner agent | Needs |
|---|---|---|
| Social media automation (idea → published) | Social Media Manager | n8n workflows + platform APIs |
| Instagram automation | Social Media Manager | Instagram Graph API (Meta app review) |
| LinkedIn automation | Social Media Manager | LinkedIn Community Management API |
| TikTok automation | Social Media Manager | TikTok Content Posting API (audit) |
| Content repurposing | Content Repurposing AI | n8n + AI model |
| AI social media manager | Social Media Manager | n8n + AI model |
| AI content creator | AI Content Creator | n8n + AI model |
| DM automation | DM Automation Agent | Platform messaging webhooks |
| Monthly content calendars | Social Media Manager | `social_posts` (ready) |
| Content approval and scheduling | Social Media Manager plus a person | Approval flow (ready) + publisher worker |

## Content lifecycle (`social_posts.status`)

```
idea → draft → needs_approval → approved → scheduled → published
                     │                         └──→ failed (retry) 
                     └── rejected → draft          cancelled (any time before published)
```

- `calendar_month` (`YYYY-MM`): the monthly calendar the post belongs to.
- `platforms`: a comma list of the platforms it is for. `content_type` is one of post, carousel, reel, story, video, article or document.
- `source_post_id`: set on repurposed versions, pointing to the original.
- `task_id`: the `ai_agent_tasks` row that carries the approval. The existing Approve / Reject drawer is the only way to move a post to `approved`, so a person always approves before anything is published.
- `external_refs`: platform post IDs after publishing, stored as JSON.

## How the integration will plug in

1. **Agents** run in n8n and report through `POST /api/n8n/agent-task`, the same way as every AI employee. Drafts are sent with `status: needs_approval`, and the result arrives through the approval callback.
2. **Accounts** are connected through each platform's OAuth flow, by a Super Admin only. Tokens are encrypted in the credentials store (as with the EduPortal and WhatsApp credentials), and `social_accounts.credential_ref` points to them. Tokens are refreshed by cron, and the account can be disconnected and revoked.
3. **Scheduler and publisher**: a cron worker, like `n8n:deliver`, picks up `scheduled` posts that are due. It publishes through the platform API with retries and back-off, writes `published` or `failed`, writes an audit log entry, and records a task for the Social Media Manager so the work appears in the activity feed.
4. **DMs and comments**: platform webhooks become conversations, as WhatsApp messages do today. The DM Automation Agent answers through n8n, and a person can take over through the same escalation flow (the `escalate` action).
5. **Go-live checklist**:
   - platform app reviews approved;
   - `SocialMediaService::ENABLED = true` in a reviewed release;
   - each agent activated from the dashboard;
   - a first post published manually from a test account.

## Rollback

`database/rollback/019_social_media_department_down.sql`. The two social tables are empty in this phase, so dropping them loses nothing.
