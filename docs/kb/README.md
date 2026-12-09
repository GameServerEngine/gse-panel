# Knowledge base pages for AI Assist

Put the ops manual and the customer how-to pages here as markdown. The knowledge index (`php tools/assistant_kb_index.php`,
also run after every panel update) cuts each page into chunks and the AI Assist search uses them as reference notes.

- Write one topic per page. `# Title` on the first line, then one `## Heading` per question or task.
  Each `## ` section becomes a chunk of at most about 1200 characters, so keep sections short and self-contained.
- `docs/kb/*.md` (and sub-folders other than `admin/`): customer how-to pages. Customers and admins can see them.
- `docs/kb/admin/*.md`: ops manual. Only the admin chat can see these.
- This README is not indexed.
- No passwords, keys or private addresses in these pages.

After you change a page, run `php tools/assistant_kb_index.php` (or press "Rebuild knowledge index" on the AI Assist admin page).
Only changed chunks are embedded again.
