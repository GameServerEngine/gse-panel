# Updates and user content

Three kinds of file, handled differently by the Panel update (modules/update/update_user_content.php):

| Kind | Examples | The update |
| --- | --- | --- |
| Code and shipped data | everything else | installs it. A file changed on the server is listed on the review page ("Files you edited") and follows the choice made there. |
| Customisable | game XML definitions (modules/config_games/server_configs/) | installs it while it is the file the update installed. Once changed on the server it is kept without asking; the review page says how many. |
| User content | news posts and settings (modules/news/data, modules/news/config.php), news pictures, ticket attachments, map pictures (uploads/) | never writes, deletes, backs up or lists it. It is not in any release. |

Rules
- A guard file in a user-content folder (.htaccess, index.php, index.html, readme.txt) is code and is installed.
- A file ending in .orig is a shipped default and is installed. The module makes its live file from it the first time it is needed (news: listings.xml.orig, config.php.orig). The live files are not tracked in git (.gitignore).
- To protect another folder, add it to update_user_content_prefixes(). The repository must keep that folder empty (add it to .gitignore).
- The repository is public: never commit anything a person made on a running panel.

Why not rename game XML files to .dist: 237 files are read directly by the code. Detecting a change by hash protects the same edits without touching the code that reads them.
