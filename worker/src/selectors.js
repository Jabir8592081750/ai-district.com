// Outlook Web (new OWA) selectors. Microsoft changes the UI over time; when a sync
// fails with "selector not found", update these and redeploy the worker.
// Accessible roles/labels are preferred over CSS classes because they change less.
export const S = {
  // Signs we are on Microsoft's sign-in pages, not in the mailbox.
  loginHosts: ['login.microsoftonline.com', 'login.live.com', 'login.microsoft.com'],
  // Mailbox shell is loaded.
  mailboxReady: '[role="main"], #MainModule, [aria-label="Message list"]',
  // Message list and its items.
  messageList: '[role="listbox"][aria-label*="Message list" i], div[role="listbox"]',
  messageItem: '[role="option"][data-convid], div[role="option"]',
  // Reading pane body.
  readingBody: '[aria-label="Message body"], [role="document"][aria-label*="body" i]',
  readingHeaderFrom: '[aria-label^="From:" i], [data-testid="SenderPersona"]',
  readingHeaderTo: '[aria-label^="To:" i]',
  // Search box.
  searchInput: '#topSearchInput, input[aria-label^="Search" i], input[placeholder*="Search" i]',
  // Category tags rendered inside a list item.
  // New Outlook renders a category chip as <span title="Search for all messages with the category Working">Working</span>.
  categoryTag: '[title^="Search for all messages with the category" i], [title^="Category" i], [aria-label^="Category" i], [data-category]',
  // Reply composer (Phase 3). We only ever click Reply / Reply all, never Send.
  replyButton: 'button[aria-label="Reply"], [role="menuitem"][aria-label="Reply"]',
  replyAllButton: 'button[aria-label="Reply all"], [role="menuitem"][aria-label="Reply all"]',
  composeBody: 'div[contenteditable="true"][aria-label*="Message body" i], div[contenteditable="true"][role="textbox"]',
  toWell: '[aria-label="To"], div[role="textbox"][aria-label^="To" i]',
  ccWell: '[aria-label="Cc"], div[role="textbox"][aria-label^="Cc" i]',
  ccToggle: 'button[aria-label="Cc"], button:has-text("Cc")',
};

// Any outgoing request whose body contains one of these markers is a send attempt.
// The worker blocks such requests at the network layer, so a send cannot happen
// even if the page or a future bug tried to click Send.
export const SEND_MARKERS = [
  'SendAndSaveCopy',
  '"MessageDisposition":"SendOnly"',
  'action=SendItem',
  '"__type":"SendItemJsonRequest',
  'SendItemRequest',
  '/SendMail',
  '"Send":true',
];
