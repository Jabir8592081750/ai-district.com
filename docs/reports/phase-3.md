# Phase 3 report: Email Intelligence

## What was built
- **AI providers** (Settings → AI providers): Anthropic Claude (default, model `claude-opus-5-5`), OpenAI, Google Gemini, DeepSeek and Groq. API keys are encrypted (AES-256-GCM) and never shown again. Providers are tried in priority order, so if one fails the next is used. Each provider has a Test button, and the page shows usage for the last 30 days (calls, tokens, estimated cost).
- **Email analysis**: every new root-Inbox email from the last 3 days (you can change this) is analysed within about 5 minutes. Working emails are always analysed. The analysis gives:
  - category: Action Required, Information Only, Waiting for Someone Else, Follow-up Required, Meeting/Schedule Update, or Unclear – Needs Review
  - priority, client, summary, important information and required action
  - deadlines, commitments and meeting changes
  - whether a reply is needed and why, and the next step
  It does not assume every email needs a reply. The results show on the email page.
- **Working workflow**:
  - Detect, register, thread (matched by subject), analyse and decide on a reply. If a reply is needed, a reply is suggested and goes to Review Replies.
  - The Working category is rechecked before drafting and again before saving to Outlook.
  - If the category is removed, processing stops and the email shows as Paused.
- **Review Replies**: shows the original email, sender, client, earlier messages in the conversation, Sheikha's understanding, the required action, the suggested reply and the recipients.
  - Actions: Edit, Regenerate (with optional instructions), Approve and Reject.
  - Every version is kept.
- **Save to Outlook Drafts**: only for an approved reply. The app checks the reply, the recipients, the Working category and that no draft already exists. Then the helper:
  1. checks Drafts for an existing copy, so no duplicate is made
  2. opens the original email and rechecks the Working category
  3. clicks Reply or Reply all, inserts the text and adds any missing recipients
  4. saves with Ctrl+S
  5. checks that the draft is in Drafts
  It **never clicks Send**, and send requests are still blocked at the network level. If it fails, the reply is kept, the real reason is shown and you get a notification.
- **Unattended Emails**: lists each email that was not finished with its reason, a recommended next step, Retry (one or all) and Mark handled. Recent Inbox sync problems are listed too.
- **Workflow History**: email steps, Outlook helper commands and scheduled jobs, with a filter and search.
- **Daily Inbox Overview** at the time set in Settings (default 7:30 PM Dubai):
  - A fresh sync is queued 20 minutes before.
  - It has the 14 totals from the spec, plus a list of important emails with subject, sender, client, summary, action, priority and next step.
  - If anything was missing (Outlook not connected, stale sync, unanalysed emails, AI or draft failures), the report is marked **incomplete** with the real reasons.
  - It is shown in Reports (archive with search), on the Dashboard and in Notifications, and can be downloaded as PDF or Excel.

## Files
- New:
  - app/Services/{Ai, AiUnavailable, EmailIntelligence, DailyReport, Pdf, Xlsx}.php
  - app/Core/Crypto.php
  - app/Controllers/{Reply, Intelligence}Controller.php
  - views modules/{replies, reply_show, unattended, workflows, reports, report_show}.php
  - database/migrations/0004_email_intelligence.sql
- Changed:
  - public/index.php (routes), bin/cron.php (3 new jobs), app/Core/Modules.php (phase 3)
  - Settings, Dashboard and email page views
  - app/Services/Outlook.php (draft results)
  - worker/src (save_draft, v0.3.0)
  - worker/install/aid-deploy.sh (now also updates the helper and itself)

## Database changes (migration 0004, additive only)
- New tables: ai_providers, ai_usage, email_analyses, email_replies and daily_reports.
- worker_commands.type gains `save_draft`. emails gains `ai_attempts`.
- New settings: ai_analysis_enabled and ai_analysis_lookback_days.

## Configuration
- An admin adds an API key in Settings → AI providers. Until then, analysis is skipped and the report says so.
- The encryption key is APP_KEY if it is set. Otherwise a key file is created automatically at STORAGE_PATH/app.key (outside the web root, mode 600). Don't delete it, or the saved keys can't be read and must be pasted again.

## Testing done
- Tested locally against a stand-in AI service: analysis, reply suggestion, approve, queue draft, the helper result, the duplicate-draft guard, the report (incomplete reasons shown correctly), PDF and Excel exports, and every new page in a real browser (no errors).
- Not yet tested against real Outlook: the reply/draft steps in Outlook Web (`worker/src/selectors.js`) are written for the current Outlook layout but need a first real run.

## Limits / outstanding
- Sheikha chat delivery of the report comes with the Sheikha module (Phase 6).
- Threading uses the subject, because Outlook Web doesn't expose a conversation id reliably.
- One-time VPS step: install the new aid-deploy so the Outlook helper updates itself from now on.

## Next phase
Phase 4: Calendar and Tasks.
