# Changelog

## 0.14.1
- The enlarged template preview was blank from the second time you opened it. Fixed.
- Clicking a link in the enlarged preview no longer empties it.

## 0.14.0
- Templates list: a "Last edited" column with the date, the time and who did it (your WordPress name, or "AI assistant"). Templates saved before this version say "Not recorded yet" until their next edit.
- Write page: a small preview of the chosen template, with example content. Click it to enlarge.
- Write page: an emoji button next to the subject. Search in English or Dutch; the emoji lands where the cursor is. Your recently used ones are on top.

## 0.13.0
- AI abilities: delete-draft deletes one draft without sending it, so an assistant can remove its own test drafts. It needs the draft_id, so the open draft is never deleted by accident.

## 0.12.0
- The plugin is now called Velo Nieuwsbrief, also in the admin menu. Drafts, templates, settings and updates carry on as before.
- Pick article: a button on every item on the Write page. Choose a published article from the list (newest first, with search) and the item gets its title, header photo, a suggested intro and an "Artikel lezen" button with the link. You can change all of it afterwards.
- The intro is the article's own excerpt, or else its first sentences.

## 0.11.0
- Keep several drafts. Pick one from the menu at the top of the Write page; it opens with its text, photos, template, service and test addresses. Your current draft is kept.
- A draft is listed by its subject, so the subject is required to save a draft or see a preview.
- A draft leaves the list once the newsletter is sent. Delete draft removes one without sending; it replaces Start over.
- Planner for Laposta: choose a date and time to send the newsletter, or leave them empty to send it right away. Planned newsletters are listed on the Write page, where you can cancel them; they then go back to your drafts.
- The date and time are saved with the draft. If they have passed, nothing is sent until you choose a new moment or clear them.
- Switching drafts warns you when there are changes you did not save.
- A Mailchimp newsletter that was already sent cannot be sent again from a second tab, as was already the case for Laposta.
- AI abilities work with several drafts: `draft_id` picks one, and `new_draft` starts another.
- Backslashes in the text are no longer lost when a draft is saved.

## 0.10.3
- Laposta: on the free plan, the "Verzonden met Laposta" badge now sits inside the email's footer, where the template has `*|REWARDS|*`, instead of in a bar across the whole window.

## 0.10.2
- Laposta: images over 1 MB are shrunk before sending, as with Mailchimp. GIFs are left alone, so they keep moving.
- Sending from a connected AI assistant no longer fails when an image has to be shrunk.

## 0.10.1
- Laposta: the unsubscribe, preferences and web version links work in the template's own text, so Laposta no longer adds a second unsubscribe line below the email.
- Laposta: links to YouTube videos no longer show up as attachments below the email in Gmail.

## 0.10.0
- Laposta can be used next to Mailchimp. Switch it on under Newsletter → Settings, then choose one of the two for each newsletter.
- Laposta emails get their feed items from the plugin, and Mailchimp's tags are translated to Laposta's.
- A newsletter that was sent with Laposta cannot be sent again by accident.
- The preview shows the current feed items.

## 0.9.1
- The Settings page shows which version is installed.

## 0.9.0
- New versions now appear under Plugins as a normal WordPress update, with the auto-update switch.
- Only a plain template ships with the plugin. Your own templates and their images are kept on the site.

## 0.8.0
- AI abilities to list, read, save, preview and delete newsletter templates.
- `{{media:ID}}` placeholder for images from the media library.
