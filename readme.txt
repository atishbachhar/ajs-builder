=== AJSB Builder ===
Contributors: atishbachhar
Author: Shuddha Coding
Author URI: https://shuddha.co.in/
Tags: page builder, drag and drop, landing page, woocommerce, header footer
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.15.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A lightweight, dependency-free drag & drop page builder with sections, columns, modules, global styles and header/footer templates.

== Description ==

AJSB Builder is a fast, self-contained visual builder for WordPress. Design pixel-perfect pages, headers, footers and reusable section templates with drag & drop, then publish them anywhere. It ships with no bundled frameworks and no upsells, and contacts an outside service only when you use a feature that needs one (see External services).

**Build visually**

* Drag & drop sections, columns and modules on a live canvas preview.
* Contextual on-canvas toolbars for sections, containers, rows and columns — add rows, edit, duplicate, delete and add columns without leaving the preview.
* Click a slide's text, button or image on the canvas to jump straight to that setting.
* Structure panel for nested selections and reordering.
* Responsive editing with dedicated Desktop, Tablet and Mobile contexts; values a smaller device doesn't set inherit from the breakpoint above.

**Sections, containers and the Row module**

* Each section is a single container with its own width, background and spacing.
* Give a section an **Anchor** and link to it with `#anchor` from any button, menu item or link; same-page links scroll smoothly and stop below a sticky header.
* Columns come from the **Row** module: 1–6 columns with per-device stacking, gaps and alignment, each able to hold further modules (including more Rows).

**60+ modules**

* **Layout** – Heading, Text Editor, Image, Button, Divider, Spacer, Icon, HTML, Shortcode, Logo, Row.
* **Content** – Icon Box (icon or letter badge), Image Box, Icon List, Counter, Testimonial, Call to Action, Accordion, Tabs, Progress Bar, Social Icons.
* **Blog** – Posts, Loop Carousel, Author Box.
* **WooCommerce** – Products, Products Carousel, Product Category Tabs, Featured Category.
* **Media** – Gallery, Video, Image Slider (classic or two-column grid slides), Logo Slider, Google Map.
* **Header/Footer** – Navigation (with mega menu and mobile drawer), WordPress Navigation, Breadcrumb, Search, Cart, My Account, Compare.
* **WordPress Widgets** – Navigation, Archives, Calendar, Categories, Pages, Meta, Recent Posts, Recent Comments, Tag Cloud, RSS.
* **Forms** – Contact Form 7.

Every module can be enabled or disabled from the settings screen.

**Global styles and presets**

* Global colors, typography and button tokens applied consistently across the site.
* Ready-made design presets, shadow presets and a font stack that requires no remote fonts.

**Templates**

* Create headers, footers and reusable section templates with display conditions and sticky options.
* Six responsive starter templates (three headers, three footers) to get going quickly.
* Save any section as a reusable template from the Structure panel.
* Import and export templates as JSON to move designs between sites.

**WooCommerce ready**

* Product grids, carousels, category tabs, a featured category module, plus cart, my-account and compare header modules. WooCommerce modules render gracefully when WooCommerce is not active.

**Performance**

* Optional browser cache, HTML minify (WordPress 6.9+), CSS minify/merge and GZIP compression under Settings > Performance. Original files are never changed.
* The first section's background image is preloaded with high priority, with separate tablet and mobile images.
* Generated stylesheets are kept in `wp-content/uploads/ajsb-builder/cache`; nothing is written inside the plugin folder, and no scripts or user-entered code are ever written to disk.

**Developer friendly**

* Every section, column and module has **CSS class** and **CSS ID** fields, and the output carries `data-element`, `data-widget`, `data-id` and `data-ajsb-id` attributes, so you can style anything from the theme's Additional CSS.
* Actions, filters and template tags such as `ajsb_builder_widgets`, `ajsb_builder_tpl`, `ajsb_builder_render_frontend` and `ajsb_builder_style_presets` for extending behaviour.

== External services ==

The plugin works without any outside service. These are contacted only when you use the matching feature:

* **Google Fonts** - when family names are entered under Settings > Google Fonts, visitors' browsers load those fonts from fonts.googleapis.com and fonts.gstatic.com on pages that use the builder. Google receives the visitor's IP address, browser details and the requested font names. [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy).
* **Google Maps** - the Google Map module embeds a map from www.google.com. Google receives the address you entered plus the visitor's IP address and browser details. [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy).
* **YouTube** - the Video module embeds the player from www.youtube.com for YouTube links. YouTube receives the video ID plus the visitor's IP address and browser details. [Terms](https://www.youtube.com/t/terms), [Privacy](https://policies.google.com/privacy).
* **Vimeo** - the Video module embeds the player from player.vimeo.com for Vimeo links. Vimeo receives the video ID plus the visitor's IP address and browser details. [Terms](https://vimeo.com/terms), [Privacy](https://vimeo.com/privacy).

== Installation ==

1. Upload the `ajs-builder` folder to the `/wp-content/plugins/` directory, or install the plugin through the **Plugins > Add New** screen.
2. Activate the plugin through the **Plugins** screen.
3. Open **AJSB Builder > Settings** to choose global styles, container width and which modules are available.
4. Edit any page or post and click **Edit with Builder** in the Publish metabox or the admin bar / row action.

== Frequently Asked Questions ==

= Does it require Elementor, Bootstrap or any other plugin? =

No. The builder is fully self-contained and has no runtime dependency on other page builders or front-end frameworks.

= Where do I build headers and footers? =

Go to **AJSB Builder > Headers & Footers**, create a template, choose a type (header or footer), set its display conditions, then design it in the builder.

= How do I reuse a section across pages? =

Select the section in the **Structure** panel and click the star icon to **Save as template**, or upload a JSON export from the **Templates** panel. Insert saved templates into any page.

= How do I add columns? =

Add a section, then click **Add Row** on its toolbar (or drop a **Row** module into it) and choose 1–6 columns. Sections themselves are single containers.

= How do I make a mega menu? =

Build a three-level menu in **Appearance > Menus** and add the Navigation module. With **Mega menu** set to *All parent items*, any top item with a third level opens as a mega panel. Choose *Only items with CSS class "mega"* to pick items yourself (enable **CSS Classes** under Screen Options and add `mega`).

= Can I control what is visible on mobile? =

Yes. Each element has per-device visibility controls, and most style values can be set independently for Desktop, Tablet and Mobile.

= Does it work with WooCommerce? =

Yes. WooCommerce modules appear when WooCommerce is active and render safely when it is not.

= How do I add my own CSS? =

Use the CSS tools built into WordPress: **Appearance > Customize > Additional CSS** in classic themes, or **Appearance > Editor > Styles > Additional CSS** in block themes. Give an element a class in its **Advanced > CSS class** field (for example `promo-box`) and target it there, e.g. `.promo-box { border-radius: 16px; }`. AJSB Builder no longer has its own custom CSS fields.

= Where did Minify JavaScript and Merge JavaScript files go? =

They were removed in 1.13.0. The plugin no longer copies, merges or rewrites scripts. Minify HTML, Minify CSS and Merge CSS files are still available.

= Why is Minify HTML not working? =

It uses the page output buffer that WordPress provides from version 6.9. On older WordPress versions the option has no effect.

= Where are the cache files stored? =

Generated stylesheets are stored in `wp-content/uploads/ajsb-builder/cache`, together with the `.htaccess` that sets the browser-cache headers. On Nginx or other servers that ignore `.htaccess`, add a long `Cache-Control` header for that folder in the server config. Use Settings > Performance > Clear cache if a page looks out of date.

== Screenshots ==

1. The builder editor with the Modules panel and live canvas.
2. Responsive editing with the Desktop, Tablet and Mobile tabs.
3. The Structure panel for selecting and reordering nested elements.
4. The Templates panel for reusable section templates.
5. Header and footer template management.

== Changelog ==

= 1.15.0 =
* Changed: the plugin is now **AJSB Builder**, in the `ajs-builder` folder with the `ajs-builder` text domain.
* Changed: functions, hooks, options and meta keys use the `ajsb_builder_` prefix, classes `Ajsb_Builder_*`, constants `AJSB_BUILDER_*`, and the REST namespace is `ajsb-builder/v1`. The template post type is `ajsb_builder_tpl`.
* Changed: CSS classes, data attributes and custom properties use the `ajsb-` prefix (for example `ajsb-b-section`, `data-ajsb-id`, `--ajsb-primary`).
* Saved pages, templates, revisions and settings are moved to the new names automatically.
* Developers: `ajsbu_*` hooks and functions are now `ajsb_builder_*`, `Ajsbu_*` classes are now `Ajsb_Builder_*`, and the `[ajsbu_wishlist]` shortcode is now `[ajsb_builder_wishlist]`. Custom CSS that targets `.ajs-*` builder classes or `--ajs-*` variables must switch to `.ajsb-*` / `--ajsb-*`.

= 1.14.0 =
* Changed: the **Font stylesheet URL** setting is now **Google Fonts**, a list of font family names. The plugin builds the stylesheet address itself. Saved Google Fonts URLs are converted; other addresses are dropped.
* Changed: per-element CSS is enqueued with the WordPress style functions instead of being printed inside the page markup, and is no longer stored in post content.
* Changed: functions, classes, constants, hooks, options, meta keys and the template post type now use the `ajsbu` prefix. Saved pages, templates and settings are moved automatically.
* Developers: hooks named `ajs_builder_*` are now `ajsbu_*`, classes `Ajs_Builder_*` are now `Ajsbu_*`, and the `[ajs_wishlist]` shortcode is now '[ajsbu_wishlist]'.

= 1.13.0 =
* Removed: the global **Custom CSS** setting and the per-element **Custom CSS** field. Use Appearance > Customize > Additional CSS (or Styles > Additional CSS in block themes) together with each element's CSS class / CSS ID.
* Removed: **Minify JavaScript** and **Merge JavaScript files**. Scripts are no longer copied or rewritten; any optimised script files left by older versions are deleted automatically.
* Minify HTML now uses the WordPress 6.9+ template enhancement output buffer instead of opening its own output buffer.
* Security: padding/margin and other size values are validated as numbers with a known CSS unit before they are output, and every CSS value is checked so it cannot break out of its declaration.
* The cache folder only ever receives generated stylesheets (`.css`).
* Header/footer template loading always closes its output buffer, even when a theme template fails.
* Image-size lookups are stored under the `ajs_builder_img_` prefix; old entries are removed by Clear cache.

= 1.12.2 =
* Fixed: numeric-looking text such as `01` no longer loses its leading zero when a document is saved or previewed.
* Sections: new **Anchor** option for one-page navigation. Links to `#anchor` now scroll smoothly, respect reduced-motion settings and leave room for a sticky header.
* Icon Box: new **Show** option for an icon or a letter badge. A cleared icon falls back to the letter, and clicking the badge in the editor opens its field.
* New **Breadcrumb** module: builds a trail from the current WordPress view with custom home/current labels, separator, colours, typography and BreadcrumbList structured data.
* Logo Slider: new **Show brand name** option. Brand names can now be displayed under their logo images, with a global show/hide switch.
* Image Box: new **Content layout** option to show the title, description and button/link below the photo instead of overlapping it.
* Image Slider: new **Buttons layout** option to show two or more grid buttons inline or stacked as a list.
* Browser cache: the cache rules now live only in wp-content/uploads/ajsb-builder/cache. The plugin no longer writes a hidden .htaccess into its own assets folder, and the one older versions wrote is removed automatically.
* AJS Canvas: the plugin now provides the `[ajs_wishlist]` shortcode while the AJS Canvas theme is active (themes may not register shortcodes), so wishlist pages and Shortcode modules keep working with AJS Canvas 1.7.6+.
* Plugin Check fixes: Stable tag matches the plugin version, and the optimizer's tag comparison is marked as not being output.

= 1.12.0 =
* Image Slider: new **Two-column grid** slide layout. Each column holds Heading, Text, Button, Icon, Image or Spacer items that can be added, removed, reordered or retyped, with column widths, vertical and per-column alignment, and column gap / mobile stacking.
* Image Slider grid items: per-device font size (one field with desktop / tablet / mobile icons), text transform, font style, colours, button style, links and hide on desktop / tablet / mobile. Item settings win over the slider-wide typography.
* Image Slider: **Reverse columns** (all devices, tablet and mobile, or mobile only) and **Dots alignment** (left, center, right).
* New **Logo Slider** module: continuous marquee or step carousel, logos per view per device, grayscale/opacity/hover effects, optional logo boxes, arrows and dots.
* Navigation: **mega menu** (all parent items or items with the `mega` class, auto or fixed columns, optional width), arrows on parent items, fly-outs that flip to stay on screen.
* Navigation on tablet and mobile: slide-in drawer or dropdown panel with accordion sub-menus at every level, close button, Esc and outside-tap to close, and a choice of breakpoint (tablet and mobile, mobile only, never).
* Sections are now single containers; columns are created with the Row module. The section toolbar's **Add Column** became **Add Row**, the section's own column is labelled **Container**, and duplicating a container copies the whole section. Older multi-column sections keep working.
* Editor: click a slide's text, button or image (or a logo) on the canvas to open that field in the settings panel. Menu buttons can be clicked on the canvas to preview the mobile drawer.
* List controls in the editor gained move up / move down buttons and show only the fields that apply to each item.
* Button module: click an icon to add it and click it again to remove it.
* Fixed: Image Slider image alt text came from the previous slide's heading.
* Fixed: Plugin Check warnings (unsanitised redirect parameter, global post handling around shortcodes and widgets).

= 1.11.9 =
* Added the WordPress Navigation module: it renders the site's default WordPress navigation (the Primary theme menu location, then any other assigned menu, then the first available menu) and falls back to the published page list when no menus exist yet. Available in the Header/Footer and WordPress Widgets groups.
* Split title, subtitle and content font sizes out of the Typography control into their own Title size, Subtitle size and Content size controls. Each one is available per device (desktop, tablet, mobile) and applies to the role-based text of every module.
* The Typography control no longer edits font size; existing Typography size values are still honoured as the desktop title size.
* Navigation now collapses into the menu toggle on tablets (≤ 1024px) as well as phones, and sub-menus open inline on touch screens so they can be reached without hover.

= 1.11.8 =
* Fixed the Typography control so the chosen font family, size and weight now apply on every module. The values were only written on the widget wrapper, so any module that declares its own font-size or font-weight on the element holding the text (titles, quotes, counters, tab labels, captions, ...) kept its own value and the control looked broken.
* The Typography control now also reaches the text inside every module on the tablet and mobile breakpoints, not just the widget wrapper.
* Buttons, inputs, selects and textareas inside the builder now inherit the module font instead of the browser default.

= 1.11.7 =
* Added the Shortcode module: render any shortcode (for example `[ajs_slider id="123"]`) inside the builder, with optional link wrapping, alignment, max width, colour and typography.

= 1.11.6 =
* Added the Row layout module: split any column into 1–6 nested columns with per-device gap, stacking and alignment controls.
* Added on-canvas toolbars for Sections, Columns and Rows (edit, duplicate, delete, add column).
* "Add Section" and the on-canvas "+" now reuse the current section instead of stacking duplicate sections.
* Renamed the column element consistently across the editor labels.
* Added the Image Box, Image Slider and Featured Category modules.
* Added the documentation reference and About screen.

= 1.11.5 and earlier =
* See the plugin's previous release notes.

== Upgrade Notice ==

= 1.15.0 =
Back up your database first: saved data and CSS names move to the `ajsb` prefix. Reactivate the plugin after updating, because its folder name changes. Custom code or CSS that uses `ajsbu_*`, `Ajsbu_*`, `.ajs-*` or `--ajs-*` names must switch to the new names.

= 1.14.0 =
Back up your database first: saved data moves to new names. Custom code that uses `ajs_builder_*` hooks or `Ajs_Builder_*` classes must switch to `ajsbu_*` / `Ajsbu_*`.

= 1.13.0 =
Custom CSS fields and JavaScript minify/merge are removed. Move any custom CSS to Appearance > Customize > Additional CSS before updating. Minify HTML requires WordPress 6.9 or later.

= 1.12.2 =
Browser-cache rules move to wp-content/uploads/ajsb-builder/cache. The old .htaccess in the plugin's assets folder is removed automatically; no configuration changes required.

= 1.12.0 =
Adds the Logo Slider module, two-column grid slides in the Image Slider, and a mega menu with a mobile drawer for Navigation. Sections become single containers with columns created by the Row module; existing multi-column sections keep working.

= 1.11.9 =
Adds the WordPress Navigation module plus per-device title, subtitle and content sizes, and makes navigation collapse on tablets. No configuration changes required.

= 1.11.8 =
Fixes the Typography control on every module. No configuration changes required.

= 1.11.6 =
Adds the Row layout module and on-canvas editing toolbars. No configuration changes required.
