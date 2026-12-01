# Storefront image slots

The owner supplies all artwork and screenshots later through the Billing > Website media library.
Until then each slot uses a neutral labelled placeholder (`modules/billing/images/website/defaults/placeholder-<slot id>.webp`). No game logos or publisher art are used.

Source: `/home/dev/projects/handoffs/STOREFRONT_WEBSITE_HANDOFF.txt`, sections 5, 9, 11, 12 and 14.
Sizes are recommendations. Uploads are checked for type, size and pixels (JPEG, PNG, WebP; max 8 MB, 16 to 8000 px) and re-saved by the server. Pick an image per slot in Billing > Website > Images & Media.

| Slot id | Where it shows | Recommended size / aspect | Suggested subject (handoff) | Status |
| --- | --- | --- | --- | --- |
| `logo_main` | Main website logo (general brand, emails) | 600 x 150, transparent PNG or WebP | Provider logo | Upload in Images & Media (s3); shown on pages in s4/s5 |
| `logo_header` | Storefront header | 320 x 80, transparent | Provider logo | Upload in Images & Media (s3); shown on pages in s4/s5 |
| `logo_footer` | Storefront footer | 320 x 80, transparent | Provider logo | Upload in Images & Media (s3); shown on pages in s4/s5 |
| `logo_light_bg` | Logo on light backgrounds | 320 x 80, transparent | Provider logo, dark version | Optional; upload in Images & Media (s3) |
| `logo_dark_bg` | Logo on dark backgrounds | 320 x 80, transparent | Provider logo, light version | Optional; upload in Images & Media (s3) |
| `favicon` | Browser tab icon | 512 x 512, square PNG | Provider mark | Upload in Images & Media (s3) |
| `social_share` | Social sharing preview image | 1200 x 630, JPEG or PNG | Cinematic gaming landscape (section 14) | Upload in Images & Media (s3) |
| `hero_background` | Homepage hero, full width | 2400 x 1350 (16:9), JPEG or WebP | Cinematic gaming landscape (section 14) | Phase s4 |
| `hero_mobile` | Homepage hero on small screens (optional) | 1080 x 1350 (4:5), JPEG or WebP | Cinematic gaming landscape, portrait crop | Phase s4 |
| `section_build` | Section A, Build Something Extraordinary (alternating image) | 1600 x 1200 (4:3) | Creative construction (section 14); section 11 SECTION A | Phase s4 |
| `section_customize` | Section B, Customize Your Gameplay | 1600 x 1200 (4:3) | Creative construction; section 11 SECTION B | Phase s4 |
| `section_management` | Section C, Game Server Management | 1600 x 1200 (4:3) | Actual Game Monitor screenshot (section 14) | Phase s4 |
| `section_files` | Section D, Files and Customization | 1600 x 1200 (4:3) | Actual File Manager / configuration editor screenshot (section 14) | Phase s4 |
| `section_ai_assist` | Section E, AI Assist | 1600 x 1200 (4:3) | Actual AI Assist screenshot (section 14) | Phase s4 |
| `section_modes` | Section F, Easy and Expert Modes | 1600 x 1200 (4:3) | Section 11 SECTION F | Phase s4 |
| `section_backup` | Section G, Backup and Restore | 1600 x 1200 (4:3) | Actual backup management screenshot (section 14) | Phase s4 |
| `section_automation` | Section H, Automation | 1600 x 1200 (4:3) | Section 11 SECTION H | Phase s4 |
| `section_community` | Section I, Community Management | 1600 x 1200 (4:3) | Survival gaming community / cooperative multiplayer environment (section 14) | Phase s4 |

Notes:
- Slot ids are fixed names used by the media library and by the defaults package. Do not rename them.
- Placement and focal point settings belong to each slot, not to the image file (section 9 and 13 of the handoff).
- Every slot must show a usable placeholder when no upload exists.
