# Changelog

All notable changes to `capell-app/form-builder` will be documented in this file.

## Unreleased

- A form can leave out its name or its description, for a page that says its own above the form.
- The form of a widget no longer offers words, buttons or a picture that its page does not show. What was already filled in stays.
- **Put this form on a page** also lists a page whose layout other sites use. The page gets a layout of its own first, and the other sites keep theirs. The list also opens with fewer queries.
- What you type on the screens for forms is kept for you until you save. Come back after a closed tab and you are asked whether to continue. Needs Capell Admin 1.0.101.
- The notice after putting a form on a page shows the names of the form and the page exactly as they were typed.
- The form editor says how large an attached file can be on your website, 12 MB unless your developer changed it. A higher number counts as that.
- An entry that was scored as spam says that its attached file was not kept. Before, it showed only the file's name and type.
- The configuration no longer has `store_submissions`, `collect_ip_address` and `collect_user_agent`: nothing read them. Each form has these switches itself.
- An entry shows the choice as the visitor read it, in the inbox and in the email to the team. Before, it showed the choice's key.
- **Status** set to spam lists the spam, also while **Hide spam** is on.
- Applying a changed site spec keeps the fields, the address and the other settings somebody changed on a form, and leaves a form deleted that somebody deleted.
- When a form with entries cannot be deleted, an entry that is still there still has its files. Entries deleted before the form was stopped stay deleted.
- The list of forms finds its newest changes through an index. Run the new migration.
- The chart above the list of forms shows once **Show charts above lists** is on in the admin settings. It is off to begin with.
- A form that is kept because of its submissions gives the same reason wherever it is deleted.
- The form on the page is the form that is sent.
- A command and a public page need less memory: the screens for forms and submissions are loaded only when somebody opens the admin.
- A question that depends on an earlier answer appears as soon as the visitor gives that answer, and a worked-out total shows before the form is sent. Before, both came only after **Submit** or on the next step.
- The link in the notice to your team about a new form entry uses the address of your installation.
- The form editor says under **Description** that visitors read it above the form. Before, nothing said so, and a note for staff could end up on the site.
- The payment pages of a form are in the language of the site. Before, they were in the language of the installation. A link that is changed or has expired says so in that language too; it said “Invalid signature.”
- On an installation with several sites, the mails of a form carry the name, the address and the logo of the site the form is on: the automatic answer, your reply and the notice to your team. Before, they named the default site. Mails of the default site look as before.
- A visitor whose enquiry is saved no longer sees an error when the queue is down, the webhook fails or another package cannot handle the enquiry. The mails and the webhook of the form now go out first.
- **Put this form on a page** asks which page and puts the form there, straight after the words of the page. Then it says whether visitors see it already, with a link to the page. It lists only the pages whose layout you may change and that do not wait for approval. Without Layout Builder it still says what your developer has to do.
- The mail about a new form entry shows a name with "&" or an apostrophe as you wrote it.
- A page no longer says that online enquiries are unavailable while its form is still loading. Without JavaScript it says that the form needs it. The link you give for getting in touch another way shows in both cases.
- When Turnstile cannot be reached, the enquiry is kept under **Spam**. Before, the visitor saw an error and the enquiry was lost.
- Installing a theme's demo again no longer resets a form that you have edited since.
- Other packages can now offer the forms of a site. A theme that lets you choose a form, such as Business, lists the active forms of the site you are editing; its list was always empty before.
- An Editor and an Administrator can now read, reply to and update the form submissions of their own site. Deleting and exporting submissions, and changing forms, are still given out by the owner. A new site has this from the start; an existing site gets it once with the upgrade, and a permission you take away stays away.
- A reply you send from the inbox arrives with your line breaks. Before, a signature of several lines ran together into one.
- On MySQL the choices of a select field keep the order you give them. They were shown in another order on the site and in the editor. Put the choices of an existing form in order once more and save it.
- The email about a new submission arrives as readable text instead of raw code. Line breaks stay, and a button opens the submission.
- A form request whose issuing site cannot be loaded, such as a site with no translation for the domain's language, is now reported and refused as having no site. It was refused silently, so the fault never reached the error log.
- Visitors can send a form after they choose an option whose key has a comma in it, such as "Reading, UK". Before, the form refused it.
- `DeleteSubmissionUploadsAction` now decides each submission on its locked row and never deletes the files of one under legal hold; its `deleteFilesOf()` refuses a held submission.
- A submission whose payload can no longer be decrypted (for example after an app key change) is no longer deleted as if it had no files. It is kept, marked as awaiting erasure and reported, and no erasure is recorded for it.
- Pressing a row under **Submissions** opens the message, and the list has a column **From** with the name the visitor filled in.
- A second form with a key the site already uses is refused at **Key**. Before, saving it ended in an error page.
- Releasing a legal hold now commits before the submission is erased, and a disk that throws while deleting a file counts as a failed deletion. A release can no longer put the hold back on a submission whose files were partly deleted: it stays released and marked, and the prune sweep finishes it.
- Deleting a submission that was awaiting erasure now records on the privacy request that kept it that it was erased, whether it was deleted on its own, with its form or site, or by the sweep.
- Submissions kept under legal hold by an erasure fulfilled before this release are marked as awaiting erasure, so releasing their holds erases them.
- The heading of the inbox is **Form submissions**, as in the menu, and is German in a German admin. It was the English word “Submissions” in both.
- A privacy erasure request is no longer marked fulfilled while a submission it covers was kept because its uploaded files could not be deleted: the Form Builder erasure fails, the request stays in processing, and it completes when run again once the files can be deleted. `FormSubmissionPrivacyErasureResultData` gains `failedIds`. The admin Delete action now says when a submission was kept for that reason.
- The database now refuses to delete a site that still has submissions recorded against it, so a raw or mass site delete can no longer remove a submission under legal hold. Permanently deleting a site through its model first deletes its submissions and their uploads through the submission delete routine.
- A site whose submissions, or whose forms' submissions, are under legal hold can no longer be permanently deleted, because the database would delete those submissions with it. Release the hold first. Requires `capell-app/core` 1.0.80.

- Privacy erasure now keeps the subject's submissions under legal hold, with their uploads, and names them on the erasure receipt. `EraseFormSubmissionPrivacyDataAction` returns `FormSubmissionPrivacyErasureResultData` (deleted count and held ids) instead of an int. A form that keeps a submission under legal hold can no longer be deleted, because its submissions would be deleted with it; release the hold first.
- The payment page of a form is given the address from **Visitor email field**. It was given the first address on the form, even when that was a colleague's.
- A submission that fails validation no longer spends the hourly per-recipient budget, so three mistakes no longer lock a visitor out for an hour. The per-address limit (12 a minute) still counts every attempt, and valid submissions to one address are still capped at three an hour.
- Throttle now keys on form, site and IP only, with a separate per-recipient cap across every email field, so rotating the address no longer earns a fresh budget.
- The Turnstile widget now renders in the public form and its token is submitted; the provider also gates submissions when heuristic scoring is off.
- The mail about a new submission is in the language of the site the form is on. It was in the language of the installation.
- Spam submissions no longer store uploads; privacy erasure, form deletion, pruning and admin deletion remove stored upload files.
- Submissions table gains policy-gated Delete, bulk delete (skipping legal holds), CSV export and an authorised file download, with new `Delete:Submission`, `DeleteAny:Submission` and `Export:Submission` permissions. Spam is hidden by default and left out of exports; the CSV streams.
- Webhooks are HMAC-signed and no longer include storage paths. Empty accepted file types fall back to a safe document and image allow-list. Success redirects must be relative or https. Notification email accepts several recipients.
- Added submission CSV export via `capell:form-builder:export-submissions` and per-form outbound webhook dispatch for successful stored submissions.
- Persisted uploaded form files to a configured disk and stored server-verified disk/path references in encrypted submission payloads.
- Added form success redirect settings and queued submitter autoresponder emails for successful stored submissions.
- Added frontend multi-step form rendering with step progress, previous/continue controls, and per-step validation before final submission.
- Memoized site-scoped submission permission lookups per actor and ability set to reduce repeated admin list/table/filter queries.
- Added configurable external spam protection providers, including a Turnstile verifier that contributes failed provider checks to the existing spam score.

## 2026-06-03

### Added

- Real `FormBuilderHealthCheck` diagnostics: probes the `forms` and `submissions` storage tables, confirms spam scoring is enabled, and verifies submission `payload`/`meta` are cast through `EncryptedDataCast` (encrypted at rest). Replaces the previous contract-only stub behind the three declared health checks.

### Changed

- Rewrote the marketplace summary, listing description, and `composer.json` description to reflect shipped functionality (site-scoped forms, encrypted submissions, triage inbox, one-click email replies) instead of an over-claiming feature list.
- Surfaced the existing admin index, submissions index, submission detail, and frontend output screenshots (light + dark) in the marketplace manifest.

### Fixed

- Spam submissions no longer resolve a reply-to address, so the admin Reply action and `Reply to` column are hidden for spam entries and `ReplyToSubmissionAction` refuses to email an attacker-supplied address.

### Prepared

- Package metadata and documentation for ongoing Capell 0.0.x package work.
