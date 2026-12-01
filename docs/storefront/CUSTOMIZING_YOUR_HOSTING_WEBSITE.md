# Customizing your hosting website

This guide is for a hosting provider who runs the GSE panel. You do not need to know PHP or web programming.
Everything is changed in the panel under **Billing > Website**. Changes are saved as a **draft** first.
Nothing reaches your customers until you **publish**.

Screenshots of each tab are in [`screens/`](screens/) (file names start with `admin-website-`).

## The tabs at a glance

| Tab | What it is for | Screenshot |
| --- | --- | --- |
| Setup | Seven steps that take a new installation to a published website | `admin-website-setup.png` |
| General | Company name, site name, brand colours | `admin-website-general.png` |
| Homepage | Hero text and buttons, section order, optional sections | `admin-website-homepage.png` |
| Media | Upload and choose images (logo, hero, section pictures) | `admin-website-media.png` |
| Featured | Which catalog games appear on the homepage | `admin-website-featured.png` |
| Customer | Customer feature cards (only services you actually offer) | `admin-website-customer.png` |
| Navigation | Which links appear in the menu and footer | `admin-website-navigation.png` |
| Company | Contact details and company information | `admin-website-company.png` |
| Legal | Terms and privacy text | `admin-website-legal.png` |
| SEO | Page titles, descriptions, sitemap settings | `admin-website-seo.png` |
| Publish | Preview, publish, revision history and restore | `admin-website-publish.png` |
| Transfer | Export and import the website settings | `admin-website-transfer.png` |

## 1. First-time setup

1. Open **Billing > Website > Setup**. It lists seven steps with a tick when each one is done.
2. Work through the steps in order. Each step links to the tab where it is done.
3. Publish at the end (step 7). Until you publish, visitors still see the default website.

A new installation already has a usable default website, so you can publish early and improve it later.

## 2. Company information

Open **General** and enter the company name and site name. Then open **Company** for contact details.
Company and contact text is plain text with light formatting. It is escaped on the public page, so it cannot run scripts.

## 3. Logo uploads

1. Open **Media** and upload the logo (PNG, JPEG or WebP).
2. Choose it in the **logo** slot. The Setup tab checks that a logo is set.
3. Uploaded files are stored outside the program folder, so a panel or module update does not replace them.

## 4. Theme colours

Open **General**. Pick a colour preset or set the brand colours. The preview on the Publish tab shows the result before you publish.

## 5. Homepage editing

Open **Homepage** to change:

- the headline and short text of the hero (the top of the page), and its buttons;
- the picture behind the hero and how it is aligned;
- the order of the sections, with **Move Up** and **Move Down**;
- optional sections, which you can turn off, or add again from the supported templates.

**Restore defaults** brings back the original homepage text and layout.

## 6. Media management

- Upload images in **Media**. Only real image files are accepted; programs and scripts are refused.
- Each image is stored under a random name, so a file name cannot change where it is saved.
- An image that a page uses cannot be deleted by accident. Remove it from its slot first.
- A slot with no upload shows a neutral labelled placeholder. Upload your own image to replace it.

Each image slot, its size and its suggested subject are listed in [IMAGE_SLOTS.md](IMAGE_SLOTS.md).

## 7. Featured games

Open **Featured**. Pick the games to show on the homepage from the games that are enabled in the catalog.
Prices and availability are read from the catalog, so the homepage always shows the real price.
A game that is disabled or not offered does not appear.

## 8. Feature visibility

Open **Customer**. Each feature card has a switch. A card is only shown when the matching service is offered,
so the website never promises something you do not sell.

## 9. Placeholder usage

A placeholder is a name in curly brackets that is filled in from your settings, for example `{support_email}`
for your support email address. Type the name, with the brackets, exactly as written in the placeholder list.

- If a placeholder is known, it is replaced with your value.
- If a placeholder is unknown, the panel shows a warning so you can fix the spelling.
- The **Insert Placeholder** button is not built yet (see the plan in `docs/plans/STOREFRONT_WEBSITE.md`), so type the name by hand.

## 10. Navigation

Open **Navigation**. Choose which pages appear in the top menu and the footer, and change the wording of each link.
You can only choose from the pages that exist on the website. Links to other sites are not possible here.

## 11. Drafts

Every change on these tabs is saved as a draft. The public website keeps showing the last published version
until you publish.

## 12. Preview

Open **Publish** and choose **Preview**. The preview shows the draft exactly as it would look after publishing.
Only signed-in administrators can open the preview.

## 13. Publishing

1. Open **Publish**.
2. Read the checks. Publishing is refused if a required item is missing, so the site is never left half-finished.
3. Choose **Publish**. The website changes in one step. If something fails, the previous website stays online.

## 14. Restoring defaults

- To reset the homepage, use **Restore defaults** on the **Homepage** tab.
- Resetting a single field is not built yet. Re-enter the text by hand, or restore the homepage.
- Restoring defaults changes the draft only. Publish to make it public.

## 15. Revision history

Each publish saves a copy of the website. The Publish tab lists the most recent revisions (up to 20 are kept).
To go back, choose **Restore** on a revision. It is copied into the draft, and you publish it when you are ready.

## 16. Import and export

Open **Transfer**.

- **Export** downloads the website settings as one file.
- **Import** loads such a file on another installation of the panel.

The export never includes passwords, payment keys, server addresses or customer data. Import checks the file before
it changes anything.

## 17. Backup and migration

To move your website to a new installation:

1. Export from the old installation (**Transfer > Export**).
2. Copy your uploaded images too. They are kept in the website uploads folder outside the program folder, so ask your
   administrator for its path and back it up separately.
3. Install the new panel, then import the file (**Transfer > Import**) and upload the images again in **Media**.
4. Preview and publish.

## 18. Update protection

Panel and module updates do not replace:

- your settings, drafts, published website and revision history (they are stored in the database);
- your uploaded images (stored outside the program folder);
- your configuration file (`config.inc.php`).

Bundled default images and text are only used when you have not set your own. A new default never overwrites your choice.

If you are unsure before an update, export the website first (**Transfer > Export**).
