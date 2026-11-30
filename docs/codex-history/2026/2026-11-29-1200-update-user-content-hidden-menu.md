# Task
Hide menu entries without removing their pages; keep user content and local edits safe during updates; ship news and notifications empty.

## User Request
"I wanted to not have the visible menu items (Notifications, Server status). Click the Open link on the dashboard and it loads the page but is not displayed in the menu; pages listed in the module but hidden. When we update it's easy to overwrite files we edited on the client, like my news here, uploaded images by users, and edits to game xml files. Detect user content and not update it, or use different extensions in the project files? The news and notifications in the project and git should be empty."

## Problem
Notifications and Server status were listed in the menu. The update flagged modules/news/data/listings.xml as edited and offered to overwrite it. The repository shipped the owner's real news posts, a news settings file, and four customer ticket pictures. The update only protected uploads/ at the panel root, so modules/tickets/uploads and modules/news/data were not protected.

## Root Cause
update_should_skip matched protected prefixes only at the start of the path (the root). Files that the server changes at run time were committed, so the manifest recorded them and later saw them as edited. Edited files are kept only when the review form is not submitted; after submit anything unticked is overwritten.

## Files Changed
modules/update/update_user_content.php (new), update_safety.php, update_manifest.php, modules/administration/panel_update.php, includes/menu_hidden.php (new), home.php, .gitignore, modules/news/config.php.orig and data/listings.xml.orig (new, empty defaults), untracked modules/news/config.php and data/listings.xml, removed from git: two old news backups and four ticket pictures, tests (modules/update/tests/user_content_test.php, tests/menu_hidden_test.php), docs/features/update-user-content.md, CHANGELOG.md, docs/TODO.md.

## Architecture Decisions
- Three classes: code, customisable (game XML: kept once changed, no questions), user content (never touched). Paths are prefix lists in one file.
- Guard files and *.orig files in user-content places are code and are installed.
- Followed the news module's own convention (live file made from .orig on first use) instead of renaming files.
- Menu: setting hidden_menu_items, default news, notifications:my_notifications, status_history:detail. Pages stay reachable (navigation.xml, not module_menus, decides what a module serves). Replaces show_news_menu. Only the signed-in user menu is affected.
- The permission repair keeps the old protected-paths rule so user-content folders are still repaired.

## Validation Performed
php -l; new tests pass; all existing update tests pass (edited_files 60, update_manifest 36, update_safety 50, rollback_retention, ownership_check, post_update_no_session, release_source). Not done: a real update on a panel, the menu in a browser.

## Remaining Work
History of the public repository still contains the ticket pictures and old news (owner decision). A "use the new shipped version" button for customised game XML. Notification events for admins and customers.
