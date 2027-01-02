## 15.3.29
- Adopted cards now show each cat’s name in the story link. The gap above the first row matches the spacing between rows.

## 15.3.28
- Selecting a widget card background colour now enables it automatically. Untick the option to restore widget defaults while keeping the saved colour.

## 15.3.27
- Match Home-to-home badge sizing, show days listed and add a Home-to-home filter.
- Show the cat’s name in Meet links and place breed beneath sex and age in both galleries.
- Reduce mobile card height and add an optional shared card background colour.

## 15.3.26
- Show neighbouring cats’ names in both galleries and add a configurable Home-to-home badge.
- Allow custom trigger phrases for Home-to-home, Bonded Pair and Indoor Only.
- Move general applications to /apply-to-adopt/ and redirect the old virtual form URL. Individual modal applications are unchanged.
- Improve the contrast of the shop’s empty card hint.

## 15.3.25

- Give the Enquiries Active and Pending Adoption pills separate background and text colours.
- Make both colours editable for Apply to adopt and Filters, including the Filters icon.

## 15.3.24

- Use “More about me” in Adoptables modals and retain “My Story” in Adopted modals.
- Style the Apply to adopt and Filters buttons with StraySafe colours.
- Configure both reservation labels and their card text colours separately.

## 15.3.23

- Featured Animals buttons now say “Meet” followed by the animal’s name by default. Custom labels are preserved and can include `{name}`.

## 15.3.22
- Show photos in individual campaign embeds and let admins hide the campaign title without hiding the photos or donation controls.
- Open campaign modals from anywhere on a card. Add separate left, centre and right alignment settings for card and status buttons.
- Use the actual gallery page and campaign short name for modal links; keep existing links usable.
- Animate campaign pawprints, with a static background for reduced motion.

## 15.3.21
- Verify Stripe Checkout before showing donation success. Count a verified live donation only once, and keep sandbox payments out of public totals.
- Add reorderable campaign photos, a split campaign modal and clipboard sharing on campaign and Adopted modals.
- Use fixed campaign gallery pages: four across on desktop, two by two on tablet and phone, with a setting to hide the filter container.
- Show the campaign name and donation controls in individual embeds without repeating the description.

## 15.3.20
- Match campaign cards and modals to the animal galleries, with horizontal progress bars in both.
- Open shared campaign links in the gallery modal rather than on a separate page; redirect older links to the gallery.
- Keep adopted and adoptable cat links working as cats move between galleries, and do not leave a duplicate profile behind after closing the modal.
- Use My Story for adopted cards and story sections, and keep the Adopted scroll hint on tablet and mobile only.

## 15.3.19
- Correct Stripe donation amounts and avoid counting one payment twice; report Live and Sandbox separately.
- Offer direct One-Time, Weekly, Monthly and Yearly choices, the global button radius and a configurable Continue accent.
- Return Stripe donors to the same page and widget with a verified payment result; handle missing return URLs.
- Add individual campaign embeds and a campaign gallery with active and closed filters, progress thermometers, and shareable, indexable campaign pages.

## 15.3.18
- Fix Stripe donation checkout by removing an unsupported Checkout Sessions field.
- Offer weekly, monthly and yearly Stripe donations; monthly remains the default and existing subscriptions are unchanged.

## 15.3.17
- Start the Donate widget even if its script loads late.
- Keep checkout errors visible and prevent duplicate submissions while checkout opens.

## 15.3.16
- Add independent gallery card label sizing, and keep modal photo thumbnails as rounded squares regardless of global button radius.
- Add Simplified 1 and Simplified 2 Impact layouts, with configurable background, text and line colours, plus separate icon and icon background colours.
- Fix the Donations Embed settings page and preserve its shortcode, examples and preview.
- Add a Longest residents selection method for Featured Animals.

## 15.3.15
- Prevent the Adopted gallery flashing a single column on refresh, keeping the newest stories first from the initial paint.
- Use the configured brand text colour on yellow suite buttons, with a contrast fallback.

## 15.3.14
- Add an optional global button corner radius while preserving widget defaults when unset.
- Let each text type follow chosen Divi or WordPress font and size variables.
- Fix the Impact title, subheading and footer controls without hiding the year selector or figures.

## 15.3.13
- Add Rescue Shop controls for fonts, text sizes, text colours and primary and secondary button colours.
- Keep text readable on the Shop’s built-in panels when the configured colours are too faint.
- Simplify e-card personalisation around the message, recipient and delivery, with creative tools still available.

## 15.3.12
- Keep loaded photos in place in the Adoptables and Adopted galleries when scrolling changes the browser’s visible height.

## 15.3.11
- Use the configured Muted text colour for age, sex and breed in both Adoptables and Adopted cards.

## 15.3.10
- Use the saved Adoptables brand colour for cat card text, with a darker shade where needed for contrast.

## 15.3.9
- Let the Shop catalogue scroll with the page without changing other widgets or the personalisation dialog.

## 15.3.8
- Fix the Adopted widget so its three-column mobile setting is respected when there is room for three cards.

## 15.3.7
- Move the Adopted story hint directly above “A little about me”.
- Add per-widget checkboxes for hiding decorative titles, headers and footers and using a transparent background.
- Keep functional controls, prior style choices and square photo sizing unchanged.

## 15.3.6
- Fix Featured Previous/Next navigation and open View animal in the Adoptables modal when enabled.
- Restore Adopted modals when enabled, including on alternate-origin previews.
- Add Shop background, header, text and button colour controls and independent Impact visibility settings.
- Keep square modal photo sizing unchanged.

## 15.3.5
- Derive animal permalinks from configured pages, retain legacy links and redirect adoption/return/rename links to current profiles.
- Render indexable animal profiles and sitemap entries with SEO-plugin metadata integration.
- Add toolbar alignment/container controls and square modal photos in both galleries.
- Add Featured Animal transparent background and hidden-header options; repair configured-page View animal links.
- Improve keyboard focus, dialog isolation, form navigation, accessible control names and announcements.

- Serve general adoption applications at `/adoption-form/` and redirect legacy links.
- Consistent single form header and centred featured widgets.
- Persist editorial default badge colours, preserve custom colours and remove CSS overrides.

## 15.3.4

- Preserve measured gallery row heights, including empty results after filtering.
- Stable `/cats/{id}/` links across adoption states; preserve legacy routes and resolve to the appropriate public widget.
- Optional exit tips in both profile modals and an optional general adoption application button.
- Expand adoption forms within the existing modal scroll region; stop repeated forced scroll resets.

## 15.3.3

- Reserve full-page grid tracks and consistent information slots in Adoptables and Adopted, including incomplete last pages.
- Add opt-in Layered waves under General > Shared styling. Minimal curves remain the default and existing colours remain configurable.

## 15.3.2

- Correct screen-fit Adoptables cards when existing favourites, breed labels and visitor view settings are enabled, including narrow WordPress page-builder columns.
- Keep names and ages clear of favourite controls; preserve a usable favourite touch target and consistent photo heights on phone-sized gallery cards.
- Combine the visitor view selector and filter control where room allows. Preserve the configured header, subtitle, footer, transparency and colours.
- Repaginate when the rendered grid exceeds the screen, rather than compressing photographs further.
- Add a separate Card breed label setting in Adoptables > Design, enabled by default; the breed remains in profiles and filters.
- Test embedded mobile galleries with theme paragraph spacing, header on/off and existing card extras across portrait and landscape viewports.

## 15.3.1

- Size animal galleries against the full screen-height budget including the title, subtitle, toolbar, pagination and footer. Honour configured rows as a ceiling and compact cards before reducing rows.
- Refine compact mobile labels and pending-adoption badges to match the live StraySafe gallery.
- Apply the selected editorial preset to adoptable profiles, adoption stories, filters, favourites and comparisons; use organised detail sections, curved purple headers, brand accents, photo framing and legible fixed navigation.
- Retain Classic styling and configured module colours, button styling, typography, width, builder order and feature switches. Replace legacy default colours with editorial accents only when not customised.
- Keep filter actions within the viewport and preserve settings when modals are moved into the document body.
- Add real-shortcode fixture checks for responsive galleries, modal navigation and custom styles.

## 15.3.0

- Introduce an editorial design preset inspired by StraySafe: Fraunces-style headings, curved edges, configurable purple and gold accents, photo-led cards and pill-shaped featured controls. Classic styling remains available.
- Feature one to twelve available animals in a responsive, manually navigated gallery. Specify random/newest count or ordered manual IDs; unavailable manual selections are skipped. Keep existing single-animal settings and shortcode compatibility.
- Add opt-out one-screen mode for public widgets, responsive galleries with a single row per page, compact quiz results, and keyboard-accessible scrolling for longer forms and content.
- Resolve featured animal links to the configured or discovered adoption page; preserve per-animal click tracking.
- Keep existing module colours, filters, custom text, card designs, data connections and payment settings.

## 15.2.3

- Restore prominent full-width cat photographs across all grid card designs.
- Crop images edge to edge into rounded square frames, without letterboxing.
- Replace tiny blog thumbnails with a photo-led editorial gallery; retain generous desktop list photos.
- Remove empty status slots, fixed text gaps and placeholder metadata while keeping card heights consistent.
- Align favourites with the footer and retain paragraph previews and accessible modal navigation.

## 15.2.1

- Fix fatal errors in payment-provider integrations and preserve other settings when saving individual providers or donation sections.
- Keep animal cards equal in height with square, uncropped photos across grid, compact, thumbnail, list and blog layouts.
- Preserve paragraph and line breaks in bounded story previews; keep status labels and row favourites clear of photographs.
- Replace oversized blog images with compact editorial rows and refine public widget surfaces, spacing and controls.
- Restore impact metrics from existing annual reports automatically while retaining built-in ASM fallback.
- Make total, icon, heading and caption sizing controls work at mobile, tablet and desktop embed widths.

## 15.2.0

- Add a top-level suite admin menu with section links and compatible redirects for older settings URLs.
- Integrate Rescue Shop, retaining existing shop data, legacy embeds and private e-card links.
- Harden shop checkout, signed webhook verification, contributor permissions and private assets.
- Add animal layout presets, three card designs and optional visitor grid/list controls per widget.
- Add impact display presets and standardise modal previous/next navigation.
- Enable an adopted-modal adoption CTA with configured or discovered adoptables page links.
- Use documented ASM built-in endpoints for supported impact totals, with optional advanced custom reports.
- Show unavailable metrics honestly; improve accessible impact descriptions and bound animal metadata descriptions.

## 15.1.2

- Preserve WordPress error handling and rollback during plugin upgrades.
- Isolate widget utility styles and restore host scroll state after dialogs close.
- Add transparent widget backgrounds while retaining paw patterns and opaque dialogs.
- Add title, subtitle and footer visibility controls across public widgets.
- Remove misleading settings and preserve values when saving individual settings tabs.
- Improve accessible field names, navigation and regression coverage.

## 15.0.8-beta

- Made the GitHub updater the sole authoritative native WordPress update source and persistently inject its verified response entry when WordPress reads `update_plugins`.
- Added native transient tracing, callback-order diagnostics, safe response-object inspection, and refresh verification before exposing Update Now.

## 15.0.6-beta

- Rebuilt the GitHub release workflow around an explicit WordPress package allow-list and immutable `rescue-plugin-suite-v*.zip` assets.
- Restricted native updater selection to the exact version-matched release asset, added release-package diagnostics/validation, and accepted verified WordPress temporary extraction paths.

- Hardened the public Adoptables initialisation lifecycle so an error at any stage, including a missing or collided public DOM element before the REST request begins, clears the loading state and shows the existing visible error state rather than leaving skeletons indefinitely.
- Added inspectable Adoptables renderer, REST URL and lifecycle-stage data attributes to distinguish a stale cached public renderer from a current widget and to pinpoint the completed public stage without persistent console logging.
- Bumped the suite asset version to 15.0.6-beta so versioned frontend assets are invalidated after this release.
- Fixed public Adoptables cards using an obsolete legacy layout order: public rendering now reads the same canonical Suite render options as the preview and falls back to the supported card-part order when obsolete keys produce no card parts.

## 15.0.4-beta

- Restored editable ASM connection controls in Integrations while retaining the integration-based admin architecture.
- Centralised ASM URL, account and credential resolution for proxy requests and embedded forms, with environment and `wp-config.php` overrides clearly identified.
- Made Adoptables application forms and standalone Forms use the same configured ASM service URL and account as all REST-backed widgets.

## 15.0.3-beta

- Replaced the competing Plugin Update Checker path with one native WordPress update pipeline, keyed by the installed plugin basename.
- Reject GitHub source archives and validate that every release ZIP has exactly the `rescue-plugin-suite/plugin-ui-suite.php` root expected by the upgrader.
- Added persistent update lifecycle tracing and diagnostics for release selection, transients, package validation, upgrader callbacks, replacement and post-update metadata.

## 15.0.0-beta

- Made the main plugin header the single authoritative suite version source, with runtime constants deriving from that header.
- Fixed GitHub update detection to include beta/prerelease tags, normalise leading `v` prefixes and compare semantic versions consistently.
- Appended Settings and Help Centre plugin action links after WordPress native action links.

## 14.0.34
- Unified the WordPress admin around a single Rescue Plugin Suite settings submenu with Payments and Updates rendered as internal suite tabs.
- Moved Payments into internal subtabs for Dashboard, General, Providers, Donation Widget, Campaigns, Gift Aid, Cover Fees, Appearance, Transactions, Reports, Diagnostics and Help, with legacy admin URL redirects.
- Moved updater controls into the suite Updates tab, corrected the canonical GitHub repository to JayS67/Rescue-Plugin-Suite, and added update diagnostics for repository, API URL, response code, versions, selected release asset and last error.
- Added a Data Source tab with Provider, Endpoints, Authentication, Field Mapping, Cache and Connection Test subtabs while preserving existing option keys and saved values.
- Removed the standalone Layout Builder top-level tab and rendered layout controls beneath Adoptables, Adopted, Statistics, Match Quiz and Forms.
- Replaced fragile inline sortable persistence with a dedicated admin sortable script that synchronises hidden fields after drag and keyboard moves, normalises order values and preserves frontend render ordering.
- Improved Registry and wide admin table responsiveness so long identifiers, values and actions wrap instead of overlapping.
- Removed duplicate editable settings from Global/shortcut pages, preserving read-only links and backward-compatible redirects without deleting saved options.
- Preserved provider credentials, payment transaction data, shortcodes and existing option keys during settings IA migration.

## 14.0.32
- Added live block editor preview controls for suite blocks.
- Added WP-Cron webhook retries with exponential backoff and webhook delivery audit logging.
- Added provider health dashboard, consent-aware enquiry analytics, and redacted support diagnostics downloads.

14.0.31
- Added animal context to application intent events without collecting embedded form answers.
- Added test and retry controls for email/webhook enquiry integrations plus a webhook retry queue.
- Added admin-only last-known-good frontend notices, upload-based image cache files with generated resized/WebP variants, richer block attributes and expanded Help onboarding/provider/accessibility guidance.

14.0.30
- Added a Help / Guide tab explaining data sources, applications, forms, shortcodes, blocks and diagnostics.
- Added privacy-safe application intent logging with CSV export plus optional email and webhook notifications for Google Sheets, Zapier, Make or CRM workflows.
- Kept embedded ASM/third-party application form submissions in their source systems; the suite records only lightweight intent metadata, not applicant answers.

14.0.29
- Added server-rendered Gutenberg blocks for key suite shortcodes.
- Added provider field-map templates and admin-safe source preview mode for staging provider switches.
- Added last-known-good feed visibility in diagnostics to show cache age/count where available.

14.0.28
- Added an admin-configurable field mapper so provider-specific fields can be mapped into the suite animal model without code changes.
- Added last-known-good feed fallbacks for adoptables and adoptions so widgets can keep serving cached rescue data during provider outages.
- Expanded cache/uninstall cleanup for last-known-good feed snapshots.

14.0.27
- Added provider diagnostics that exercise the selected source through the public REST routes and show counts, statuses and sample keys.
- Added report fallbacks so summary and in-care statistics can be derived from adoptables/adoptions feeds when provider report endpoints or ASM custom reports are unavailable.
- Expanded cache/uninstall cleanup to include provider diagnostics and Shelterluv/PetPoint transient caches.

14.0.26
- Removed user-facing Plugin defaults so the suite is rescue-neutral.
- Added live configurable Shelterluv and PetPoint connector paths for adoptables, adoptions, reports, in-care counts and image proxying.
- Added shared frontend CSS/JS assets, analytics rate limiting, and full uninstall cleanup.

# Rescue Plugin Suite 14.0.25

## Fixed
- Added mobile Safari-focused image rendering safeguards for adoptable/adopted cards and modals.
- Added critical modal fallback styles so direct-linked animal modals do not flash unstyled before utility CSS is ready.
- Adoptable and adopted modal galleries now eager-load visible images and retry transient image failures before removing missing photos.

# Rescue Plugin Suite 14.0.24

## Improved
- Removed the trailing divider after the adopted modal below-story text while keeping the separator before it.

# Rescue Plugin Suite 14.0.23

## Improved
- Moved the divider-wrapped adopted modal text block below the animal story.
- Updated adopted modal settings labels so the configurable text is described as below-story content.

# Rescue Plugin Suite 14.0.22

## Improved
- Added subtle divider lines before and after the adopted modal text above story section.

# Rescue Plugin Suite 14.0.21

## Improved
- Moved the adopted modal tip below the adoptables CTA block and above the "Scroll to read my story" prompt.
- Reduced top and bottom padding around the configurable adopted modal text above story section.

# Rescue Plugin Suite 14.0.20

## Improved
- Adopted modal headers now show the shelter code under the animal name instead of repeating sex and age.
- Reduced adopted modal tip text size.
- Moved the "Scroll to read my story" prompt below the adoptables CTA block.
- Tightened spacing around the configurable modal text above the story.
- Increased the adopted modal Story heading size and weight.

# Rescue Plugin Suite 14.0.19

## Improved
- Widened the adopted modal story area so it spans the modal beneath the photo/details row.
- Changed adopted modal details from four narrow cards to a two-column card grid matching the Adoptables modal style more closely.
- Moved the configurable adopted modal text above the story section and clarified the settings label.
- Added "Scroll to read my story" hints to adopted modals.

## Fixed
- Restored close-on-outside-click for adopted modals by handling clicks on the empty viewport as well as the backdrop.

# Rescue Plugin Suite 14.0.18

## Improved
- Moved adopted modal story text into the photo column beneath the gallery thumbnails, matching the Adoptables modal flow where longer narrative content sits below the images instead of beside them.

# Rescue Plugin Suite 14.0.17

## Added
- Added social metadata previews for modal deep links, including animal title, shelter code, description excerpt and primary image.

## Improved
- Adoption quiz result cards now route the whole card to the configured Adoptables UI page and open the matching animal modal.
- The in-modal adoption form now loads in an isolated eager iframe so Shelter Manager's parser-loaded form script can render beside its target without duplicate page IDs.

## Fixed
- Removed failed or unpublished photo slots from Adoptables and Adopted modal galleries instead of showing broken image thumbnails.

# Rescue Plugin Suite 14.0.16

## Added
- Added Global settings for the Adoptables UI page URL and Adopted UI page URL.
- Added direct adopted modal links, adopted modal sharing and direct-link opening from `?adopted=...` URLs.

## Improved
- Featured animal and adoption story widget links now route to the configured UI pages and open the relevant modal instead of sending visitors to the standalone profile layout.
- Animal sitemap and list schema URLs prefer configured UI modal URLs when available, while retaining standalone profile fallbacks.

## Fixed
- Fixed the adoptables modal application form loader so the ASM form script is inserted next to its target and blank renders show a visible error instead of an empty panel.
- Fixed duplicated gallery photos caused by the image proxy serving later photo slots as fallbacks for missing requested slots.

# Rescue Plugin Suite 14.0.15

## Fixed
- Fixed Adoptables and Adopted widgets rendering as blank space when an HTML/entity processor decoded inline JavaScript entity strings and broke script parsing before the widgets could reveal themselves.

# Rescue Plugin Suite 14.0.14

## Added
- Added a Global cache bypass toggle so ASM/Custom API data and SEO profile feeds can skip plugin transients for immediate content updates.
- Added Adoptables and Adopted settings to hide the upper previous/next pager while keeping the lower pager.
- Added a configurable adopted-modal section with custom text, button label and URL for linking visitors back to the adoptables page.

## Improved
- Made adopted fallback cards link to their canonical `/happy-endings/{animal-id}-{animal-name}/` profile pages for better crawlability.
- Made adopted profile and sitemap feeds respect the selected Custom API source where configured.
- Expanded cache clearing to include the SEO profile-list transients.

## Fixed
- Prevented hidden settings subtabs from resetting unrelated fields when saved.
- Made frontend pagination scripts tolerate disabled upper navigation controls.

# Rescue Plugin Suite 14.0.13

## Fixed
- Removed duplicate core initialization from the class file so hooks and handlers register once through the main plugin file.
- Restored the bundled Forms module aliases and made them use the configured Suite ASM account.
- Added accessible dialog roles, focus trapping and focus restoration for Adoptables filters, animal, favourites and comparison modals.
- Added focus trapping to the Adopted modal.
- Escaped feed-provided text in dynamic card, modal, quiz and story HTML rendering.
- Restored moved adoption forms to their original page position when the modal closes.
- Prevented settings exports and setting packs from including API keys and password-type global credentials.
- Fixed invalid wrapper markup in the Adoption Stories widget.

## Improved
- Made Custom API a live selectable data source from the Global tab.
- Expanded Custom API normalization for common feed fields such as `id`, `name`, `breed`, `age`, `description` and `adoption_date`.
- Made Custom API and ASM proxy caches respect the suite cache settings, and clear both ASM and Custom API cache keys from the cache tool.
- Added Favourite to the modal header layout builder action order.

# Rescue Plugin Suite 14.0.12

## Fixed
- Prevented the Adoptables modal, filter overlay, favourites overlay and comparison overlay from flashing as unstyled content during page refresh.
- Added critical inline hiding that works before Tailwind CDN utilities are available.
- Constrained modal SVG icons during initial rendering so navigation arrows cannot briefly expand to their browser-default size.

# Rescue Plugin Suite 14.0.11

- Reworked ASM application success detection so the modal scrolls to the top even when Shelter Manager does not dispatch a conventional form submit event.
- Detects confirmation text, major form replacement, button activation and iframe reloads.
- Resets every relevant modal and nested form scroll container repeatedly while the asynchronous confirmation is rendered.

# Rescue Plugin Suite 14.0.10

- Fixed the Adoptables application form so the modal scrolls back to the top after submission.
- Added delayed scroll correction for Shelter Manager's asynchronous form replacement.
- Expanded success-message detection and submit-button detection.
- Scrolls the modal viewport itself rather than the page behind the modal.
- Retained the single-form-instance fix and all V14 SEO and modal functionality.

# Rescue Plugin Suite 14.0.9

- Fixed the Adoptables modal form conflict when the same ASM adoption form is already present elsewhere on the page.
- Prevented duplicate `asm3-onlineform` IDs, which stop Shelter Manager's embedded form script from initialising the modal copy.
- The modal now reuses the existing, already-initialised page form and temporarily moves it into the modal.
- If no form exists elsewhere, the Suite creates the single ASM form instance only after Apply is clicked.
- The form is restored to its original page position when the user returns to the animal details.
- Retained submission success scroll-to-top behaviour and all V14 SEO and modal features.

# Rescue Plugin Suite 14.0.8

- Restored the proven V13.6.15 adoption-form rendering method.
- The exact application-form shortcode saved in Plugin Suite settings is now rendered server-side inside the Adoptables modal.
- The Apply button only switches the modal from animal details to the already initialised form, avoiding failed AJAX and dynamically injected ASM scripts.
- Added a visible configuration error if the saved shortcode is unavailable.
- Retained the post-submission modal scroll-to-top behaviour and all V14 SEO and modal improvements.

## 14.0.7
- Fixed Adopted modal text colours not following the configured Primary text and Muted text colour settings after the modal is moved under the page body.
- Preserved the configured brand colour, modal width, typography variables and font family inside the detached modal.

## 14.0.6
- Restored the adopted date inside the Adopted modal only.
- Removed adopted-date badges from Adopted UI cards.
- Rebuilt the Adoptables Apply form loader to use the exact Suite setting as its source of truth.
- The form now loads on demand and explicitly executes the returned ASM script after inserting the form container.
- Added clear loading and error states for the application form.

# Rescue Plugin Suite changelog

## 14.0.5

- Fixed the Adoptables Apply view by actually rendering the exact application-form shortcode saved in Plugin Suite settings.
- Removed a duplicated MutationObserver declaration that could break the Adoptables modal script.
- Moved the Adopted modal directly under `document.body` so theme headers and transformed page containers cannot sit above it.
- Added robust page scroll locking while preserving the visitor’s original page position.
- Made the Adopted modal’s own content area independently scrollable on desktop and mobile.
- Removed the redundant Adopted/date information card from Adopted modals.
- Replaced the header date line with useful animal details.

# 14.0.3

- Loads the exact adoption-form shortcode saved in Suite settings when the Apply button is selected.
- Executes external scripts returned by the configured form shortcode so ASM forms initialise reliably inside the modal.
- Preserves application-form settings when Adoptables options are saved.
- Adds previous and next picture controls, thumbnail navigation and swipe support to Adopted modals.
- Adds previous and next adopted-cat navigation to Adopted modals.
- Resolves adopted dates from all supported ASM adoption and movement date fields, including UK-formatted dates.
- Removes a duplicate JavaScript declaration that could stop Adopted UI initialisation.

# 14.0.2
- Fixed Adoptables modal Apply buttons failing to display the bundled adoption form after upgrades from legacy shortcode settings.
- Added backwards-compatible `adoption_form` and `volunteer_form` shortcode aliases.
- Fixed Adopted cards failing to open their modal because the modal attempted to call an undefined analytics function.
- Retained all V14 SEO, filtering, proxy, reservation and modal features.

# 14.0.1
- Fixed a JavaScript syntax error in the Adopted UI card accessibility label that left the widget hidden as a blank space.
- Retained all V14.0.0 SEO profile, sitemap, metadata and structured-data features.

# Rescue Plugin Suite changelog

## 14.0.0 - SEO and profile architecture

- Added crawlable individual profile URLs for adoptable cats at `/cats/{animal-id}-{name}/`.
- Added crawlable adopted success-story URLs at `/happy-endings/{animal-id}-{name}/`.
- Added canonical URLs, meta descriptions, Open Graph and X card metadata for animal profiles.
- Added compatibility filters for Yoast SEO and Rank Math canonical and description output.
- Added a custom WordPress XML sitemap provider for adoptable and adopted animal profiles.
- Added server-generated ItemList structured data to Adoptables and Adopted pages.
- Added Dataset structured data to Statistics pages.
- Added WebApplication structured data to the adoption matching quiz.
- Added NGO and ContactPage structured data where relevant.
- Added semantic headings, sections, forms, live regions and more descriptive image alternative text.
- Added crawlable profile links to Featured Animal, Adoption Stories and Quiz results.
- Updated the adoption quiz to retain exact cumulative AND matching across all selected preferences.
- Added accessible no-JavaScript guidance to online forms.
- Retained all V13.6.18 modal, filter, reservation, form-scroll and proxy-settings fixes.

## 14.0.4
- Restored the adoption form to server-side rendering using the exact shortcode saved in Plugin Suite settings.
- Removed unreliable AJAX insertion of the ASM external form script.
- Removed `defer` from the Suite-generated ASM form script so it runs immediately after its target container.
- Moved adopted previous/next cat controls inside the modal as a contained footer.
- Corrected adopted modal current-cat indexing and navigation button state.
- Improved adopted modal sizing and mobile navigation layout.
