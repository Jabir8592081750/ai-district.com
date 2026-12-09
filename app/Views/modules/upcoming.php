<?php use App\Core\Icon; use App\Core\View;
$plans = [
  'sheikha' => 'Persistent conversations, file uploads, project context and @skill invocation, routed through the multi-provider AI gateway.',
  'projects' => 'Projects with instructions, files, knowledge, conversations, tasks and meetings, each scoped by permissions.',
  'skills' => 'Reusable @skills with instructions, reference files, output preferences and version history.',
  'work_emails' => 'Root Inbox monitoring through an authorised, user-visible Outlook Web session, with 3CX and RMM subfolders excluded by default.',
  'review_replies' => 'Review, edit, regenerate and approve suggested replies, then save them to your real Outlook Drafts. Nothing is ever sent automatically.',
  'unattended' => 'Emails that failed analysis, need review or failed draft creation, each with the reason and a retry option.',
  'calendar' => 'Day, week, month and agenda views from Outlook, in Dubai time, with conflict and change detection.',
  'tasks' => 'Central task list linked to emails, meetings, clients and projects, with reminders and reports.',
  'meetings' => 'User-started recording with a visible indicator, live transcript, summary and action extraction.',
  'meeting_history' => 'Searchable meeting records, transcripts, decisions and approved or ignored actions.',
  'clients' => 'Client profiles with contacts, devices, network, cloud services, contracts and history.',
  'company_profile' => 'Import CSV, XLSX, PDF and DOCX with field mapping, duplicate detection and preview before import.',
  'renewals' => 'Renewal records with 60/30/15/7-day reminders and renewal emails routed through Review Replies.',
  'document_studio' => 'Generate proposals, incident reports and technical documents from your templates, with version history.',
  'image_generation' => 'Image generation through providers that actually support it, with history saved per project.',
  'reports' => 'Daily Inbox reports, task, meeting and renewal reports with PDF and Excel export.',
  'workflow_history' => 'Every workflow run, with its status, retries and failure reasons.',
];
?>
<div class="empty upcoming-page">
  <div class="empty-icon"><?= Icon::svg($module['icon'], 'icon lg') ?></div>
  <span class="pill">Phase <?= (int) $module['phase'] ?></span>
  <h2><?= View::e($module['label']) ?> isn't built yet</h2>
  <p class="muted"><?= View::e($plans[$key] ?? '') ?></p>
  <p class="muted small">This module is planned for Phase <?= (int) $module['phase'] ?>. It shows no sample data, so nothing here can be mistaken for real records.</p>
  <a class="btn" href="/">Back to dashboard</a>
</div>
