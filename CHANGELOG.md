# Changelog

All notable changes to `parisek/styleguide` are documented here.
Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Releases before [0.4.0] have moved to [`CHANGELOG-archive.md`](CHANGELOG-archive.md).

## [Unreleased]

### Added

- **The tools UI contract 0.2.0 holds the shadcn-vue theme** (#361). The new file `frontend/ui-contract/shadcn.css` is for a tool that uses stock shadcn-vue components, test-kit first. The chrome of the styleguide does not import it, so nothing changes in the catalogue.

### Fixed

- **A fragment link inside a web component stays in the preview in Chromium 161.** With `iframe.base_href` set, a click on `<a href="#x">` in an open shadow root opened the base URL instead of scrolling. Chromium 161 names the shadow host, not the link, as the source of the navigation, and the render relay did not know it.

## [1.45.1] - 2026-12-29

### Fixed

- **The outage screen loads nothing from outside in more cases** (#356). `maintenance:render` left an `@import "…"`, an `image-set("…")` and a `url()` written with CSS escapes in the inlined stylesheet, so a browser still asked for them. A brace in a comment inside `@font-face` left broken CSS, and `</style` in the CSS ended the stylesheet early. **The output can differ, so `maintenance:render --check` reports a committed screen as stale once: render it again.**
- **A large data URI no longer empties the stylesheet of the outage screen** (#357). From about 1 MB on, the screen was written without its CSS and the command did not say so.
- **A dollar sign or a backslash in the project name no longer breaks the catalogue** (#358). A name such as `Cost $0` stopped the page from loading, and `Price $10` lost its number. The same is true for every other text that the settings of the catalogue carry.
- **An entry answers only to the exact name of its folder.** On a file system that ignores letter case, `Card` opened the component `card`, also past an `auth` callable that denies `card` by name. It is a 404 now, as on Linux. A folder and a template that differ in case (`Button/button.twig`) open under the name of the folder only, also when the list shows the name of the template.
- **The "Code" view shows only a file of the entry's own templates folder.** With a list of template roots it could show the fixture of a second root. A link out of the templates folder is not shown any more, as in the views of the template, the CSS and the JS. The same is true for a fixture that Twig reads from another folder (a `project` entry in `namespaces`, or a host's own loader) or from no file at all. That includes a component folder that is itself such a link; it still renders.
- **`maintenance:render` and `front-controller:init` write through no link** that waits beside the output file, and change the mode of no other file. `front-controller:init --force` keeps the read and write bits of an existing `index.php`, but not its execute bits; PHP needs none.

### Changed

- **The Symfony micro-kernel names a temp directory that it cannot vouch for** (#337). A new container writes one line to the PHP error log when a group or another user can write to that directory and it has no sticky bit (`/tmp` normally has one), when a directory above it is open to everybody, when PHP cannot read the mode, or when the web server serves the directory. The catalogue keeps working. The message for a directory that someone else owns now names `STYLEGUIDE_CACHE_DIR` as the way out.

## [1.45.0] - 2026-12-29

### Added

- **A project can supply the tab title of the outage screen** (#310). The optional template `maintenance-title.twig` in the templates folder holds it, so the project's own string tools see the text. Before, the title was a string that only the package contained: an extractor that removes unused entries dropped its translation, and the next `maintenance:render` gave a translated page with an English title. Without the file the title is the same as before; a file with that name in the templates folder is now the title. **The packaged shell changed, so `maintenance:render --check` reports a committed screen as stale once: render it again.** A project with its own `maintenance-document.twig` and no title file sees no change from this.

### Fixed

- **The text of the chrome is easier to read** (#272). An automatic check for WCAG AA contrast now runs on the screens, menus and drawers of the chrome in both themes. Small grey text (counts, section headings, field descriptions, sizes) was too faint, above all in the dark theme. It now uses the muted text colour of the UI contract. The type labels of the fields table were almost unreadable in the light theme. The empty checkboxes of the width menu have a clearer edge. In the dark sidebar the names of the entries that are not selected are now brighter than their counts. The line numbers in the code panel are clearer.
- **Every preview frame has an accessible name**, and a control whose label did not hold its visible text now does (the language, the tile density, the warnings badge).
- **The command palette keeps the keyboard focus while it is open and gives it back when it closes.** The active result is exposed to assistive technology through `aria-activedescendant`, and the input shows its focus. The arrow keys scroll the list to the active result, and in a low window the whole palette stays on screen.
- **A closed sidebar on a narrow screen takes no keyboard focus.** Before, Tab went through every hidden link first. After a choice in the open sidebar of a phone the focus goes to the button that opens it.
- **A link in a variant's description opens, from the keyboard too, and no longer selects the variant.** The whole tile header was one button around it. Now only the name is. The link has an underline, as in the description bar.
- **The list of problems opens when the sidebar is closed on a wide screen.** The warning mark of a tile opened a window without a size, and the page took no clicks until Escape.
- **In the overview, a used component that the catalogue does not have is plain text.** It was a button that did nothing.
- **`maintenance:render --check` sees a change in a configured folder** (#345). It looked for the templates and the catalogue in the conventional folders only. With `bootstrap.namespaces` or `bootstrap.translations_path` set to another folder, it called a changed screen current. The same is true for a short locale code (`--locale=cs` for `cs_CZ.mo`) and for the PHP API without a templates folder or without a locale. **Such a project can get one "stale" after the update: render the screen again.**

## [1.44.2] - 2026-12-26

### Fixed

- **The Symfony micro-kernel refuses a temp directory in which any local user could replace its cache.** The cache holds PHP that the kernel runs. The kernel checked its own directory, but not whether everybody can write to the one above it without the sticky bit. A normal `/tmp` has that bit and needs no change. **On a host whose temp directory has mode 0777 the catalogue now answers 500, with the reason in the PHP error log.** Set the sticky bit with `chmod +t`, or name a private directory in `STYLEGUIDE_CACHE_DIR`. Windows is not affected.

### Documentation

- `README.md` recommends `STYLEGUIDE_CACHE_DIR` on hosts where several users share the temp directory (#331).

## [1.44.1] - 2026-12-26

### Security

- **A request could render an entry that `components.include`, `pages.include` or a per-entry `auth` rule hides.** Twig reads a backslash as a slash, and the checks did not. A slug that is not one plain folder name now answers `404` on the catalogue, iframe and render addresses. Only a catalogue whose `templates_path` is one string was affected, not a list, and a request could not leave `templates_path`. Update when a catalogue on a public address uses one of the three.
- **The Icons page removes more from an SVG file.** The page kept every element it did not know, so an icon with HTML inside `<title>` or `<desc>`, or with a disguised link, could run a script. It now keeps drawing, text, filter and animation elements only, and drops a link or a CSS value that leads outside the file, a CSS function it does not know, and a CSS value with a backslash. An attribute that is not SVG or `aria-*` goes too, `data-*` included, because Alpine.js on the page runs `x-init`. `<title>`, `<desc>`, `<metadata>` and `<image>` do not reach the page any more; the files stay as they are.

## [1.44.0] - 2026-12-26

### Added

- **A project can turn on escaping in `styleguide.yaml`** (#327). `bootstrap.autoescape: true` sets Twig's `html` strategy on the environment the package builds and escapes the input of `|typography`. Until now only `twig_options` could set the strategy, which `bootstrap:` refuses and a project on `FrontController` cannot pass, and `|typography` printed the markup of a plain-text value in both modes. A template marks HTML with `|raw`. The default is `false`, so the key changes nothing until a project sets it. Do not use `|typography` in an attribute: it can turn an escaped quote back into a plain one. Needs `parisek/twig-typography` 1.6. A project that comes from 1.3 or 1.4 also gets `mundschenk-at/php-typography` 7, which refuses a setting of the wrong type (`set_hyphenation: 1`): write a real boolean or array, or require `mundschenk-at/php-typography: ^6.0`. `maintenance:render --check` reports a committed outage screen as stale after the key changes.

## [1.43.0] - 2026-12-26

### Added

- **The Symfony micro-kernel can keep its cache outside the temp directory** (#311). Some hosts clean `/tmp` by age or open it to a monitoring agent, and both broke the cache of `StyleguideKernel`. The environment variable `STYLEGUIDE_CACHE_DIR` names another directory: an absolute path of an existing directory outside the static directory and the document root. It must belong to the PHP user or root, and nobody else may write to it without the sticky bit. The kernel creates its private directory there. A wrong or empty value is a 500 with the reason in the PHP error log. Without the variable nothing changes.

### Changed

- **`FrontController::run()` turns debug on only where the environment clearly asks for it.** Before, every `APP_ENV` except `prod` had debug on, and only the exact value `APP_DEBUG=0` turned it off. Now debug is on by default in `dev` and `test` only, `production` counts as `prod`, and `APP_DEBUG` is read as a boolean: `1`, `true`, `on` and `yes` are on, every other value is off, also an empty one. **To keep debug in an environment with another name, set `APP_DEBUG=1`.** DDEV and `APP_ENV=dev` need no change.

### Fixed

- **The debug toolbar stays out of component previews on Symfony 8.1 and later** (#315). In debug, `StyleguideKernel` removes the profiler token from a preview between Symfony's profiler listener and its toolbar listener. Symfony 8.1 moved both, so the fixed position between them was wrong and the toolbar rendered across the bottom of every preview. The position now follows the installed profiler listener. The profile stays at `/_profiler`. Production was not affected.
- **An unusable cache directory answers with a message, not an empty 500** (#311, #317). When `StyleguideKernel` refused its cache directory or could not write to it, the visitor got an empty page. With `display_errors` on, the page named the directory and the user id. `FrontController::run()` now answers with status 500 and a short plain text, and writes the directory and the reason to the PHP error log. Without debug it also turns `display_errors` off for the request, so no other PHP warning or error prints a server path; a host that disables `ini_set()` or sets `display_errors` with `php_admin_value` keeps its own setting. A host that handles the kernel itself still gets a `RuntimeException`.
- **`APP_BUILD_DIR` and `APP_SHARE_DIR` no longer move the cache of the Symfony micro-kernel.** Symfony reads both variables for its own applications. When a host set one for another application, `StyleguideKernel` wrote its compiled container or its cache pool there: outside its private directory, without the checks, and in one container for all catalogues. Both now stay in the cache directory. `STYLEGUIDE_CACHE_DIR` moves it.

## [1.42.1] - 2026-12-25

### Fixed

- **The Symfony micro-kernel rebuilds a cache that lost files** (#311). Many hosts clean the system temp directory by age, file by file, and `StyleguideKernel` keeps its compiled container there. In production it loaded the container without a check. When a file that every page needs was gone, every request was a 500 until someone deleted the cache by hand. The container's main file now looks for all the other files of the container. When one is missing, Symfony builds the container and its routes again and the request goes on. Symfony must be able to write the new container. While it cannot, on a full disk for example, every request is a 500, even when no page needs the lost file; 1.42.0 still answered then. The check is one `is_file()` call per file. On Linux with PHP 8.3 it took 0.06 ms for the 94 files of a production container, and 0.4 ms with `open_basedir`. A host that uses the bundle in its own kernel sees no change.
- **The Symfony micro-kernel closes a cache directory that others can read** (#311). `StyleguideKernel` keeps its compiled container in a directory that only the PHP user may open, and refused the directory as soon as its mode gave group or others any bit. A monitoring agent that added a read-only ACL entry for itself was therefore a 500 on every request, until someone repaired the mode by hand. The kernel now throws the cache away, sets the mode back to 0700, writes a line to the PHP error log and builds the cache again. The directory holds the caches and the logs of all projects of that user, so each of them starts new ones, and a request that runs at that moment can fail once. Update all projects of one PHP user: when this happens while a project on 1.42.0 or older builds its cache, that project can stay on a 500 until someone deletes the directory. It does not reuse the old cache: below that directory the umask of the PHP process decides who can write, and the container is PHP that the kernel includes. A directory that others can write to, that belongs to someone else or that is a link is still refused. So is an open one that the kernel cannot repair: others could put something else in its place, because of the owner or the mode of the temp directory, or it is part of a container image. The README names the conditions.

## [1.42.0] - 2026-12-07

### Added

- **A host reads sidecar data outside the catalogue** (#307). `styleguide_data()` answers only while the catalogue renders a fixture, so a host that renders the same fixture itself (a page fixture served as a live page) could not read its sidecars. The new `@api` class `SidecarData` resolves a reference with the catalogue's grammar, checks, `placeholder:` nodes, `src:` / `url:` rebasing and errors. The host registers its own `styleguide_data` function in a Twig extension, backed by `SidecarData::resolve()`, and passes the entry it renders and its request's `templateUrl` and `homeUrl`. The catalogue's `styleguide_data()` now resolves through the same method; its behaviour does not change. Specification R5.5.

## [1.41.0] - 2026-12-05

### Added

- **The host sets the asset base per request in bundle mode** (#303). The bundle gave every fixture `templateUrl` from `Request::getBasePath()`, and that context variable hid a host Twig global of the same name. A host whose assets live in another folder per catalogue had no way to correct it: the YAML refuses `templateUrl`, and the controller and the factory are `final`. The new key `styleguide.asset_base_resolver` names a service that implements `StyleguideAssetBaseResolverInterface`. The bundle asks it once per request, after `styleguide.config_resolver`. Its value becomes `templateUrl` in every fixture and the base of every rebased asset path; `null` keeps the computed base. The bundle accepts `''`, a root-relative path or an `http(s)` URL and throws for any other value. A missing service, or one of the wrong class, stops the container compile. Without the key nothing changes. Specification R3.14.

## [1.40.0] - 2026-11-30

### Added

- **Compare columns and board frames show the pinned-height mark** (#269). Since 1.38.0 a preview pinned because its height depends on the viewport says so in the toolbar and on a variant grid tile. A compare column and a board frame are pinned by the same rule, but they showed no mark, so a pinned column read as a clipped component. Each now shows the same chip, with the measured deltas and the pinned height in the tooltip and the accessible name: a compare column next to its caption, a board frame in its name row. On the board the chip scales with the name, and a narrow name row hides the frame size first, so the name stays readable.

### Fixed

- **`renderObserved()` also refuses for a hidden component** (#297). A host function whose name is a catalogue entry (`component_card`) beats `component_*`, so 1.39.0 refuses to return a trace without those calls. The check read the ids from the filtered list, so a component that `components.include` hides but a listed one calls was missed. It now reads the ids without the include filter, so an entry with only a marker file (ADR-0009) counts as well. A test also pins the `_` to `-` mapping (`component_image_text()` is `image-text`).
- **Doctor no longer fails a build when the host owns the render path** (#297). `Doctor::runFor()` reported a `renderObserved()` refusal as a `render` error, also for a deliberate host `addFunction('component_*')`. The refusal is now `Parisek\Styleguide\UnobservableRenderException`, a subclass of `LogicException`, so a caller that catches `LogicException` keeps working, and doctor reports it as a `render` notice. The render check is then skipped, so a configuration that fails only when it renders is not caught there.
- **Doctor reports a host helper on a locked environment** (#297). With `StyleguideTwigExtension` registered by the host on an initialised environment (README § *If your environment is already initialised*), the package can register nothing, so a host `addFunction('placeholder')` or `addFilter('resizer')` looked the same as the closed set. The host's version rendered, but `diagnostics()['shadowed']` and `Doctor::runFor()` did not name it. `diagnostics()` now compares the effective definition of each package helper with the package's own and with the extras' (`IntlExtension` after the package extension is not a host definition). Specification R5.15.

## [1.39.0] - 2026-11-29

### Changed

- **A host Twig helper with the name of a package helper wins** (#267). A component now renders with the host's `placeholder()`, `\|resizer` or other same-named function or filter, as in production, in every mode: an extension in `twig_extensions`, a service in `styleguide.twig_extensions` (micro-kernel and bundle) and an extension on a `twig` environment. Before, the package helper won there without a message, because Twig initialises the functions added one at a time last. Only `addFunction()` / `addFilter()` on a `twig` environment already let the host win. The package's own `StyleguideTwigExtension` and the extras it registers itself (`IntlExtension` and the others) do not count, so `\|format_date` stays the package's. The extras are whole extensions, so their own `create_attribute()` or `\|typography` still renders over a host extension's one of the same name, and a host extension's `\|format_date` loses to `IntlExtension`. A host `addFunction()` / `addFilter()` still wins over them. A host that registers `StyleguideTwigExtension` itself wins only with an extension registered after it. `component_*` and `page_*` are not under the rule: they are the catalogue's render path, so the package keeps its own over a host extension (a CMS kit on a shared environment), and the trace and `renderObserved()` keep working. A host `addFunction()` of those names still wins, as before. ADR-0011. A host function whose name is a catalogue entry, such as `component_card` for an existing `card`, always beat `component_*` in Twig's lookup and bypassed the trace; `renderObserved()` now refuses it and names it. A host helper that names no entry (`page_title()`) does not count. `diagnostics()['shadowed']` lists each shadowed helper and `Doctor::runFor()` reports each as a `twig` notice; `styleguide doctor` on the command line does not see `twig_extensions`. Specification R5.15. **Upgrade:** a host that relied on the package's version of a same-named helper renames its own helper or keeps it out of the catalogue's environment.

### Fixed

- **An entry link inside SVG or a shadow root moves the SPA route** (#291). Inside a preview, the SPA turns a click on a link to another entry into a route change (#250). It looked the link up with `event.target.closest()` and read `link.href`, so it missed a link inside an open shadow root (the target there is the host) and an SVG `<a>` (its `href` is not a string). The browser then navigated the iframe, the route followed with `replace`, and Back skipped the previous entry. The SPA now finds the link in `composedPath()`, covers `<a>` and `<area>` in HTML and SVG (`href` or `xlink:href`), and resolves the link against the document base, as the browser does (`href=""` counts as a link, and only C0 controls and spaces are stripped). A link without its own `target` now takes the one of `<base target>`, so such a link opens where the browser would open it. A closed shadow root stays out of reach.

## [1.38.2] - 2026-11-27

### Fixed

- **A fragment link in a render scrolls again when `iframe.base_href` is set** (#289). The `<base>` that `base_href` adds is also the base of a bare `#x`, so with `base_href: "/"` a table of contents, a skip link or a "back to top" link opened the site root inside the iframe. The render relay script (`render-relay.js`, already the first script of every render) now turns that navigation into a fragment navigation of the render. It scrolls (also on a repeat click), fires `hashchange` and sets `:target`, as on the live site. The markup is not changed, so a project script that reads `getAttribute('href')` sees `#x` as on the live site. With the Navigation API the script cancels the navigation itself, after every click handler of the project and after every `navigate` listener the project added before the click: the click event is not touched, a handler that prevents the default keeps its click (also when it then calls `history.pushState()`), and `stopPropagation()` anywhere does not lose the fix. A project handler that moves the URL itself in the same click (`replaceState()`), dispatches another click first (a menu that closes itself with `toggle.click()`) or runs for more than a second does not lose the fix; the relay waits up to five seconds for the link's own navigation. In a browser with the Navigation API but without `NavigateEvent.sourceElement`, a scripted `link.click()` is not covered. Without the API it acts on the click on `window`, and covers a handler that stops propagation on the link, inside it or around it, in either phase (Alpine `@click.stop`, `@click.capture.stop`). Two gaps stay there: `stopImmediatePropagation()` before the relay's listener, and a project listener on `window` added after the relay, which sees the click as prevented. `<a>` and `<area>`, SVG links (`href` or `xlink:href`) and links in an open shadow root are covered. `href="#"`, a modifier key, `target` other than `_self` and `download` are left to the browser. Middle-click and "copy link" still give the URL the `<base>` makes. The Playwright tests of this fix run in Chromium, Firefox and WebKit (`frontend/playwright.config.js`, CI installs the three engines): Firefox and WebKit start a link's navigation after the click task, Chromium within it. In the SPA preview, a click on a place in the same render is now left to the browser; before, a frame with `?theme=dark` or `?locale=` moved the route to the same entry and nothing scrolled.

## [1.38.1] - 2026-11-15

### Fixed

- **A page with a full-screen section no longer stretches its preview** (#277). A page whose hero (or any section inside it) sets a viewport floor, such as `min-h-[calc(100svh-4rem)]`, was never probed: 1.38.0 asked only component renders. On 1.35.0 such a board frame grew to the 20,000 px ceiling; on 1.38.0 the zero-height probe stopped the loop, but the iframe was then sized to the page, the hero resolved its floor against that whole height and filled the preview with empty space. Now a page is measured as before and then shown briefly at that height and read again. When it grows by more than 64 px, its height depends on the viewport (a section with a viewport floor, a frame floor with padding or a header and footer around it, `vh` spacing): shown whole it would fill with empty space or lose its bottom, so it is pinned and scrolls inside. A frame floor its content fills keeps the page whole, and so does a page shell (`iframe.page_wrapper_class`), whose floor 1.37.1 already corrects for its surround. An app shell (a root such as `height: 100vh` or `calc(100vh - 4rem)`, next to a header or a skip link) has nothing to measure at zero height; it is now asked as a component is and pinned, where before it grew by the body margin on every measure up to the ceiling. A measure puts the scroll position inside a pinned preview back, so it never moves the reader. Measured on 297 page renders (the six projects and the kit catalogue of portadesign/draty-z-porty, at 1440, 768 and 320 px): pages without a viewport-dependent section grew by 0 or 41 px, the three pages with a full-screen hero by 3,409 px or more. Single preview, variant grid, compare and board use the same check. Specification R7.10.

### Changed

- **A pinned preview takes the designed frame of its surface instead of 640 px** (#277). One rule for every surface and kind (`designedViewportHeight()` in `lib/previewHeight.js`): the preset height, else for a width above 1024 px the catalogue frame of that width (16:10, the frame the grid tiles show), else for 1024 px and below the screen of the nearest phone or tablet preset (320 px → 568 px, 375 px → 667 px, 768 px → 1024 px), else 640 px (Full). This applies to `render: chrome` entries, to components whose content follows the viewport (#133) and to pages (above). A component pinned at a custom width of 900 px is now 1201 px tall (the proportions of the 1024 px tablet), a compare column of 320 px is 568 px tall and one of 1440 px 900 px, and a board frame takes the board's frame height. The viewport height mark (#263) names the actual pinned height, a pinned page has its own sentence („Ve své výšce … px se stránka zvětší o … px.“), and in Full mode, where the single preview fills the pane, no mark shows. A pinned preview follows a change of width or preset in the menu without a new load.

## [1.38.0] - 2026-11-09

### Added

- **A pinned preview says so** (#263). When a preview is pinned at 640 px because its content follows the viewport (#133), the toolbar shows a muted label „Výška podle viewportu“ / "Viewport height" next to the viewport size, and a variant grid tile shows a small chip in its header. The tooltip (`title`, and the `aria-label`) names the measured deltas, for example "Viewport +800 px → content +320 px. The preview is pinned at 640 px.", so a wrong pin can be reported instead of read as a clipped component. The label is not shown on a grid or a comparison, where each tile measures its own document. Below the `md` breakpoint the toolbar shows the chip form instead, with the full text in its tooltip. It uses the UI contract tokens only (`text-ui-muted`, `border-ui-control-border`, `rounded-ui-pill`, `h-ui-control`).

### Fixed

- **A component with viewport units no longer grows its preview** (#133). A root with a `min-h-dvh` (or `svh`, `vh`) floor outside `render: chrome` made the preview grow by its surround (the 48 px inset padding, say) on every measure, up to the 20,000 px ceiling: the iframe was sized from the document, and the floor resolved against that iframe. On every measure the SPA now asks each document whether its content follows the viewport: it reads the height of the component roots (the in-flow children of the inset wrapper, or of `body` in the other render modes) with the iframe briefly at 400 px and at 1200 px. The inset wrapper carries a new `data-sg-inset` attribute so the SPA can find it; the wrapper itself is not measured, because it stretches when the project's body is a flex row or a grid with a viewport min-height. A child that grows by more than 64 px between the two follows the viewport, and the preview is pinned at 640 px and scrolls inside, as a `render: chrome` entry already was. A content that outgrows both probes, a short one and a `position: fixed` overlay are not pinned. The answer is per document, so a grid tile, a compare column and a board frame each get their own; a short default fixture next to a full-height variant keeps its content height. Only component renders are probed; a page render keeps its content height. Every render without a page shell (components, and pages without `iframe.page_wrapper_class`) is now also measured with its iframe briefly at zero height, as shelled pages were since 1.37.1, so a short component no longer stays at the 400 px floor the single preview starts at. Content that is all out of flow (a `<dialog>`) keeps the document measure. Only the iframe element in the SPA changes during a probe; the component's DOM is not touched. Specification R7.10.

### Changed

- **Stamp Release keeps the `CHANGELOG.md` link references up to date** (#245). A new `scripts/changelog-links.py` moves `[Unreleased]` to the new tag and adds `[X.Y.Z]` with the range from the newest earlier tag (by semver, so a tag without a heading still ends the range). The run fails if the reference block is missing. The same script has a `check` mode: the `Tests` workflow and `composer check` fail when a heading has no reference, a range is invalid, or `[Unreleased]` does not start at the newest tag. This PR adds the 31 missing references (1.16.0 to 1.37.1) and moves `[Unreleased]` from v1.32.0 to v1.37.1. `RELEASING.md` no longer asks for a manual edit.

## [1.37.1] - 2026-11-08

### Fixed

- **A page preview shrinks back to its content** (#255). A page render inside the `iframe.page_wrapper_class` shell (`min-h-dvh`, `main` set to `grow`) could only grow: the shell is never shorter than the iframe, and the iframe was sized from the document, so any moment the content was taller than its settled state (first paint before Alpine.js, a late font) fixed the height and left an empty band above the footer. In the reproduction a 768 px compare column ran away to over 7000 px. The single preview, variant grid tiles, compare columns and board frames now share one measure (`lib/previewHeight.js`). A shelled page is measured with its iframe briefly set to zero height, so no viewport floor (on the shell or on `body`) adds height, and content in `body` outside the shell is still counted; the page's own DOM is not touched. When the shell's floor is the viewport, the SPA injects one `<style id="sg-shell-floor">` into the render that takes the space around the shell (body padding for a fixed header, margins) off that floor, so the shell sits flush with its content instead of leaving that much empty band and inner scroll. The measure re-runs on resize, on DOM changes in a shelled page (once per frame) and after every web-font batch (`loadingdone`). The shell carries a new `data-sg-page-shell` attribute so the SPA can find it. Renders without a shell keep the document measure, so a `<dialog>` overlay still gets a height. Viewport units inside a component (#133) are not covered.
- **Template discovery no longer depends on directory order.** `ComponentParser` walks each template root sorted by path. Before, the walk followed the filesystem's order, so the order of parse warnings — and, when one root holds two templates with the same id, which one claims it — could differ from one machine or checkout to the next. That flipped the `LegacySingleRootTest` snapshot on CI.

## [1.37.0] - 2026-10-26

### Fixed

- **Links in canvas mode stay in canvas mode** (#250). A render opened with `?canvas` used to leave canvas on the first click: a link to another entry (`/styleguide/page/about`, from a data `url:` or from `homeUrl ~ 'page/about'` in Twig) opened the SPA with its sidebar. The render endpoint now rewrites, in the canvas output only, the `href` of each `<a>` whose path is `<mount>/(component|page|doc)/<slug>` to `<mount>/render/<kind>/<slug>?canvas=1`. It carries the request's `locale` and a `dark` theme unless the link sets them, and keeps the link's own query (`variant`) and fragment. External, `mailto:`, `tel:`, anchor, asset and other catalogue links are not touched. Without `?canvas` the output is unchanged. The standalone back-bar link carries `data-sg-chrome` and keeps pointing at the SPA. The scan knows comments, raw-text elements (`script`, `style`, `textarea`, `title`, `xmp`, `iframe`, `noembed`, `noframes`, `noscript`, `plaintext`) and quoted attribute values, so nothing outside a real `<a href>` changes; on a PCRE failure the render goes out unchanged.
- **A link to another entry inside the SPA preview moves the SPA** (#250). Clicked inside the preview iframe, `/styleguide/page/about` used to load the render in the iframe only: the URL, the sidebar, the toolbar and `?locale=` stayed on the old entry. Now the click moves the SPA route, in the single preview, variant grid tiles, compare columns and the active board frame. The route keeps `?locale=` unless the link names its own; a link's `?theme=` sets the iframe theme; `?variant=` is not carried to another entry (as with a sidebar click); a fragment is kept and scrolled to. A new tab, a modifier key, `download` and other targets are left to the browser. A navigation the click does not see (a script, a form) is caught on load and the route follows with `replace`.

## [1.36.0] - 2026-10-22

### Added

- **`styleguide lint` rule `null-content`** (#242). Lint renders every fixture (each `styleguide.twig` and variant) through `renderObserved()` and warns about each `component_*()` / `page_*()` call that got `null` content, with the fixture, the calling template, the Twig line and the called component. A forgotten fixture key no longer fails the render (#240), so this is how CI sees it. The rule is on by default when a `styleguide.yaml` is found (`--config`, or `./styleguide.yaml`, or `./static/styleguide.yaml`). It adds about 12 ms per fixture (almeva, 99 fixtures: 0.09 s to 1.3 s). `--no-render` turns it off. With no loadable `styleguide.yaml` the rule is skipped and STDERR says so. A fixture that renders with HTTP 4xx/5xx or throws is a `render-failed` notice, because the null check for it did not finish. It never changes the exit code, so a project whose fixtures need host Twig extensions does not go red by upgrading.
- **`.styleguide-lintignore.yaml` entries take `component`.** A `null-content` entry names the calling template (`file`) and the called `component`, and needs both: one template can call several components. `stale-ignore` reports an entry that no longer matches, but only on a run that rendered every type. `component` on any other rule is refused.
- **`renderObserved()` returns `null_content`.** A list of the calls that got `null`, with `component`, `kind`, `fixture` and `caller` (`template`, `line`). Additive: `html`, `status`, `calls` and `unobservable` are unchanged, and `calls[].arguments` still reads `[]` for a null call.

### Fixed

- **`component_*()` and `page_*()` accept `null` content** (#240). A template that passes an optional sub-object straight through, such as `{{ component_pagination(content.pagination) }}`, gave the helper `null` when the fixture omitted the key. The signature was `array`, so the render route answered 500. The helpers now take `?array` and render `null` as `[]`, as Drupal does. Each such call writes a warning to the render log (`error_log`) with the helper, the caller template and the line. A string or number as content still throws. `styleguide lint` reports it as the `null-content` rule (see Added above).

## [1.35.0] - 2026-10-13

### Added

- **`styleguide list --sections` and `show` name the section of a component.** With `components.sections` in `styleguide.yaml` (`--config`, or found by convention), `--sections` adds `section`, `section_entry`, `section_tier` and `section_hidden` to each component. `show` adds the same four fields without the flag. They come from the resolver the catalogue uses. The flag without the key exits `1`.
- **`styleguide doctor` checks `components.sections`.** It warns about an exact duplicate entry and about an entry that another one shadows. It gives a notice for an entry that takes no component and for the components in hidden sections. Matching is judged against the components of `templates_path` before `components.include`, so a project that ships no e-shop components gets no finding for a shared base's E-shop entry. A notice does not fail CI.

## [1.34.0] - 2026-10-13

### Added

- **`components.sections` sets the sidebar sections** (#231). It is an ordered list of entries. Each entry has an `id`, a `label` (a string, or a map of language to string) and what it takes: a `kind`, a `category` or a list of component ids. The most specific entry wins. A `fallback` entry takes the rest, and `hidden` keeps a section out of the sidebar. The key replaces `group_by`; both together throw. The resolved list reaches the SPA as `componentsSections`, and `/api/components` adds `section` to each item. The sidebar, the grid chips, the board, the overview (which keeps the configured order and does not move Blocks first) and the toolbar breadcrumb read the order and the label from it (a language map follows the chrome language). A section with no listed component is not shown. A hidden section leaves the sidebar, the grid, the board, the overview, the Fields page and the search; its components still render by URL, and a usage chip names them without a link. A "Hidden: N" toggle in the sidebar shows them again, behind the same gate as the Code panel (`show_source`). Without the key, nothing changes.

## [1.33.0] - 2026-10-10

### Added

- Name the existing pill, toolbar, and preview-frame styles through UI contract 0.1.0. The contract supports explicit synchronization into other tools without a runtime dependency.

### Changed

- **The committed `dist/` bundle is rebuilt with new major frontend libraries.** It now ships Vue 3.5.43, Pinia 4, Vue Router 5, Tailwind CSS 4.3 and Vite 8. Composer consumers need no action: they get the rebuilt assets with the package. Frontend development needs Node 22.18 or later. Composer consumers still need only PHP.
- Update the frontend test tools to Vitest 5, jsdom 30 and Playwright 1.63. The pointer-event tests of the board build their events with an init dictionary, because jsdom 30 makes `MouseEvent` fields read-only.
- Update Vue to 3.5.43 to address GHSA-g2v6-rqmx-r4w6 in its server-renderer dependency. Ship third-party licence notices with the assets.
- Schedule weekly frontend dependency updates. Group compatible update candidates. Add a full-tree npm audit CI gate and document advisory handling.
- Document the `without` filter that `parisek/twig-attribute` 1.7.0 registers. The helper-name test and the og-image render test accept both the old and the new behavior of that package: the filter list includes its extension, and the `id` attribute may print with raw or escaped quotes.

## [1.32.0] - 2026-10-08

### Added

- **An entry needs no empty `<id>.twig`.** A folder `<kind>/<id>/` is an entry
  when it holds any of `<id>.twig`, `<id>.yaml` or `styleguide.twig`. Before,
  only `<id>.twig` counted. The first root with any marker owns the folder, and
  a marker that is a symlink out of its root does not count. A folder with
  `<id>.twig` behaves as before. Without it, the render endpoint uses the
  default fixture. An entry with `<id>.yaml` and no fixture is listed with its
  metadata and has no tile (`has_styleguide` is `false`). `components.include`,
  `pages.include`, `listDirectories()`, `/api/files` and `styleguide lint`
  follow the rule. A folder whose name starts with `_` stays out. See
  [ADR-0009](docs/adr/0009-an-entry-needs-one-marker-file.md).

### Changed

- **A render error hides the server's template paths when `show_source` is
  off.** A failed `/render/<kind>/<slug>` still answers 500. The page now says
  "This entry cannot be shown." instead of the Twig message, because a Twig
  loader error lists the absolute template directories of the server. The full
  message goes to `error_log()` as
  `[parisek/styleguide] render of <kind>/<slug> failed: …`. With `show_source`
  on, the page shows the message as before. The rule is the one of ADR-0006:
  `show_source` off is the default for a catalogue without `auth`, so a host
  that leaves it off, or sets it to a value that is not a boolean, sees less
  detail on a failed render. Add `show_source: true` to a catalogue behind a
  login to keep the detail. `Renderer` takes a new last argument,
  `$showErrorDetail`, which defaults to `true`.

- **A folder with `<id>.yaml` or `styleguide.twig` and no `<id>.twig` is now an
  entry.** `ComponentParser::listDirectories()` reports `hasTemplate: true` for
  it, and a root that holds only such a folder now owns it. Before, both were
  false.

## [1.31.0] - 2026-10-07

### Added

- **`styleguide.config_resolver` picks the catalogue per request (Symfony bundle).**
  The key is the id of a service that implements
  `StyleguideConfigResolverInterface::resolve(Request): string`. The service
  returns the path of a `styleguide.yaml`. One kernel can then serve one
  catalogue per host, for example one per project subdomain. The bundle calls the
  resolver on every request and builds a new `Styleguide` for each one. It keeps
  nothing between requests. The key excludes `config`: setting both, or neither,
  fails when the container compiles, and the message names both keys. For an
  unknown host the resolver throws `NotFoundHttpException`. The catalogue then
  answers 404 with a fixed message that carries no host and no path. A resolved
  path that is not a readable file fails with a clear error. A host that sets
  `config` works as before. Every resolved file must keep the default mount
  `/styleguide`.
- **A host adds its own Twig functions to the catalogue.** A new run-truth key,
  `twig_extensions`, takes a list of Twig extension objects. The package adds
  them to the environment it builds, so a template can call `url()` or read a
  global such as `build_url`. In the Symfony bundle the config key
  `styleguide.twig_extensions` takes service ids. A missing id, or a service
  that is not a Twig extension, stops the boot with a message that names the
  id. A map instead of a list stops the container build, with a message that
  names `styleguide.twig_extensions`. The key cannot be set in the YAML, and it cannot be combined with `twig`.
  Without it nothing changes.
- **`templates_path` takes a list of roots.** The first root is the strongest, for
  example a project over a shared kit. The catalogue lists the union of the roots.
  The first root that holds `<kind>/<id>/<id>.twig` owns that whole folder: its
  `<id>.yaml`, fixtures, data files, `css/` and `js/` come from that root only.
  Twig finds a template the owner does not have in the next root, so a project
  override of one component is used by every kit component that calls it. A path
  from one root must stay inside that root, so a symlink from root 1 into root 2
  is refused. In `ComponentParser::getWarnings()` and `GET /api/health`, a warning
  carries an extra `root` key (`templates_path[N]`) when the catalogue has a list
  of roots, also for a list of one root. A string `templates_path` behaves
  exactly as before, down to the shape of a warning. `vendor/bin/styleguide maintenance:render` refuses a list
  with exit code 2 instead of writing into a folder nobody named.
- **`components.include` limits the catalogue to a list of components.** The key is
  a list of component ids next to `components.group_by`. The sidebar, `GET
  /api/components`, the search data, the overview, the grid and `vendor/bin/styleguide
  list` show only these components. A request for a component outside the list
  answers 404: the render route, `/api/source`, `/api/markup`, `/api/files` and
  the deep link `/component/<id>`. A component outside the list still renders when
  a listed component calls it, so a gap in the list never breaks a page. The package
  does not scan dependencies; the host writes the full list. A listed id that is not
  a component is an error that names the id, at boot and in `doctor`. A value that is
  not a list of ids is an error too. An empty list shows no components. Without the
  key nothing changes. Pages are not filtered by this key. The `usage` data names
  only listed components and pages: an id of a hidden component, or an id that is
  neither, is dropped from the API, the CLI output and the sidebar.
- **`pages.include` limits the catalogue to a list of pages.** The key is a list of
  page ids next to `pages.group_by`. The sidebar, `GET /api/pages`, the search data,
  the overview and `vendor/bin/styleguide list --type=page` show only these pages.
  A request for a page outside the list answers 404 on the render route,
  `/api/source`, `/api/markup`, `/api/files` and the deep link `/page/<id>`. An id
  that is not a page is an error that names the id, at boot and in `doctor`. A value
  that is not a list of ids is an error too. An empty list shows no pages. A listed
  page that has no metadata appears with a title taken from its id (`boat-rental`
  becomes `Boat rental`); an unlisted page without metadata stays out, as before.
  Without the key nothing changes. Components are not filtered by this key. The
  `usage` data names only listed pages as well: with both keys set, both filters
  apply, and an id that is not listed is dropped.

## [1.30.1] - 2026-10-05

### Changed

- **The board tells a section from a group inside it.** A section heading is
  larger and has a rule above it; a page category under `pages.group_by:
  category` has a smaller, muted heading beneath the Pages heading. Both show the
  number of entries. The space above a heading is now larger than the space
  below it, so a heading no longer sits against the row above. "Fit all" lets the
  height run four windows tall (it was two), because a catalogue with many
  categories stacks many rows.

### Fixed

- **A wide row fits.** The lowest zoom is 2 % (it was 5 %), so "Fit all" fits a
  row of 29 frames, such as the Blocks of a large kit, instead of cutting it off at
  the right edge.

## [1.30.0] - 2026-10-05

### Added

- **A board view in the overview grid (#186).** The grid page (`/styleguide/grid`)
  has a switch, "Mřížka" / "Plátno" ("Grid" / "Board"). The board shows the
  same filtered entries on one large surface, one row per sidebar section
  (one per category for pages with `pages.group_by: category`), each entry a
  live iframe at the grid's width. The section chips, the text filter and the width
  buttons act on both views. Scroll pans the board. Ctrl or Cmd with the wheel,
  a trackpad pinch, the `+` and `-` keys and the buttons zoom around the
  cursor; "Fit all" (`0`) fits the width and `1` is 100 %. A click on a page makes it interactive (menus, accordions, links
  work; Ctrl+wheel and Esc still reach the board). A drag pans, as with a hand
  tool. A click selects a frame; the arrows walk between frames, `F` zooms to
  the selection, Enter or a second click makes the page interactive, Ctrl+Enter
  opens it, and Esc steps back. Each name shows the measured size, "1440 × 2806".
  The address carries the view (`?view=board&zoom=35&at=1200,300&sel=page:homepage`),
  so a link opens the board where you were. A click on a page name opens the page,
  and the choice of view, section and text is remembered. A prototype: the measured limits are
  in the review request.

## [1.29.2] - 2026-10-01

### Fixed

- **The front controller keeps the asset base behind a rewrite to a script in a
  subdirectory (#184).** `RewriteRule ^styleguide(.*)$ /wp-content/themes/x/static/index.php`
  leaves `Request::getBasePath()` empty, because the request URI does not start
  with the script path. Every stylesheet, script and font of the preview then
  came from the domain root and returned 404. When `getBasePath()` is empty, the
  controller now uses `rtrim(dirname(SCRIPT_NAME), '/')`, the formula of the
  library front controller, with each segment URL-encoded. A host at the domain
  root, in a subdirectory, or behind `X-Forwarded-Prefix` is unchanged.

## [1.29.1] - 2026-09-30

### Fixed

- **No more flash of the interface with raw keys.** Until the interface
  strings and the catalogue have loaded, a small loader stands in for the
  interface. The ring fades in after 250 ms, so a fast load shows a blank
  page and no loader. A failed load ends the wait, and so does a request
  that never answers, after 10 s. A ⌘K pressed meanwhile opens the palette
  and focuses it once the interface is up.
- **The grid's filter chips, the width buttons and the text filter share one
  height.**

## [1.29.0] - 2026-09-30

### Fixed

- **A `responsive: false` entry ignores the stored width preset (#178).** A doc
  page, or any entry with `responsive: false`, has one width and no width
  toolbar. It still read the preset chosen on another entry, so it showed a
  phone bezel, chassis and rotate button with no control to clear them. Such an
  entry is now always the full preset. Responsive entries keep the stored one.

### Changed

- **The overview fits every section side by side (#180).** The grid used three
  columns at most, chosen by window breakpoints. It is now
  `repeat(auto-fit, minmax(min(100%, 22rem), 1fr))` in an `@container`, so the
  column count follows the width the page has. An entry's id sits on its own
  row under the name and breaks when it is long. Pages come first, then Blocks,
  then the other sections in the mode's own order; under `components.group_by:
  kind` Blocks no longer come after Basic elements and Parts. The sidebar order
  is unchanged.

## [1.28.1] - 2026-09-30

### Fixed

- **`_xt()`, `__t()`, `_nt()` and `_nxt()` translate again.** Since 1.18.0 the
  bundled translators are runtime callables (`[StyleguideRuntime::class,
  'translateWithContext']`), and the aliases looked their base translator up
  with `is_callable()`, which rejects that shape. Every alias returned its
  source string, whatever the `.mo` held, while `_x()` and `__()` on their own
  translated. The lookup now resolves the runtime through the environment, as
  Twig does, passing the environment to a translator that asks for it. A host
  that registers its own translator first keeps it; one that needs the
  template context cannot be called from an alias and yields the source string.

## [1.28.0] - 2026-09-30

### Added

- **A width toggle in the overview grid.** Buttons in the filter bar set the
  width every tile renders at: the project's `viewports.compare` widths,
  smallest first, or 375, 768 and 1280 without them. The choice is kept in
  the browser (`sg-grid-width`). The widest width is the default.

### Changed

- **The component sections are flat lists with variant counts.** The
  sidebar no longer groups components, neither by name prefix
  ("Widget - one") nor, with `components.group_by: kind`, by `category`.
  Each row shows its variant count on the right, the number the grid
  tile badge shows. The order stays `weight`, then name. There is no
  option: a group count next to a variant count would read as the same
  thing. The Pages section keeps its groups.

- **Basic elements no longer render in a narrower frame in the grid.**
  Every tile renders at the chosen width, so a pagination no longer wraps
  in a 480 px frame at desktop width. A frame narrower than the tile is
  scaled up to fill it.

## [1.27.0] - 2026-09-30

### Added

- **`builtin_pages` switches off the package's own pages.** In
  `styleguide.yaml`, `builtin_pages: { fields: false, overview: false }`
  removes Pole / Fields and Přehled / Overview from the sidebar, and their
  URLs show the landing instead. Any of `foundations`, `icons`, `fields`,
  `overview`, `grid` can be switched off. Switching Foundations off makes
  the grid the landing. The landing cannot be switched off, and an unknown
  page or a non-boolean throws at construction. Absent, nothing changes;
  the SPA receives `disabledPages` only when a page is off.

## [1.26.0] - 2026-09-30

### Added

- **JavaScript errors from the previews** appear under the warning badge,
  next to the skipped templates, and as a small mark on the variant tile or
  compare column where they happened. `dist/render-relay.js`, loaded by
  `render-cell.twig` as the first script in `<head>`, reports uncaught
  errors, unhandled rejections, `console.error` calls and files that failed
  to load, before any project script runs. A file rather than an inline
  script, so a `script-src 'self'` CSP lets it run. It posts only when
  framed, only to its own origin, the first 50 errors per document;
  `console.error` still reaches the console.
  Identical errors are grouped with their places (tile · width). Errors go
  with their iframe (another entry, theme, reload, unticked width, a link
  inside the preview, also to a page without the relay). **Every
  render now carries this script**; a render opened on its own posts
  nothing. The badge's tooltip and dialog title become general ("Katalog
  hlásí problémy", "Upozornění"), with the template list as one section.

### Fixed

- **A compare column no longer stays collapsed after a width is ticked in
  between.** The strip filed each measured height under the column's
  position, but kept the existing iframes alive by width. A new width in
  the middle shifted the positions; the kept iframes never loaded again, so
  a column showed only its top 96 px.

### Changed

- **The width menu is a checklist; the compare button is gone.** Every row
  of the toolbar's width menu now has two controls. A click on the row
  shows that width alone, as before. A tick on its box (or Shift+click on
  the row) adds the width, and two to four ticked widths show side by side in the compare
  strip that 1.24.0 introduced. The trigger names the set (`3 šířky ·
  320 · 768 · 1440`); unticking back to one width returns to the single
  preview. The custom width follows the same rule: Enter shows it alone,
  `+` or Shift+Enter adds it. Full is a choice only, since it has no pixel
  width. For assistive technology the row is a `menuitem` named "Ukázat
  jen …" and the box a `menuitemcheckbox` named "Přidat vedle: …" (ticked:
  "Odebrat z porovnání: …"), so no
  control says "checkbox" and does something else on Enter. Arrow keys move
  between lines (Up/Down) and between a line's box and row (Left/Right),
  keeping the column across lines with one control. Opening the menu moves
  the focus onto the line on screen; Escape or a choice returns it to the
  trigger. Menu items sit outside the Tab order, so Tab goes from the menu
  to the custom width and the orientation, an ordinary form below it; Tab
  out of the popover closes it; the orientation is disabled (not only
  greyed out) while comparing.
- **`viewports.compare` now lists the project's widths instead of adding a
  button.** The menu shows them first ("Šířky projektu") with a "Porovnat
  vše" action that ticks them all. **Visible without the key:** every
  catalogue now gets checkboxes in the width menu, so any two to four widths
  compare. A width listed twice is merged (`[320, 320]` lists one project
  width, without "Porovnat vše"); 1.24.0 accepted such a list, so it is not
  refused. Otherwise the key's format and validation are unchanged.
- **Compare captions show the rendered height**: `320 × 443 · 95 %`
  instead of `320 px · 95 %`. The height is the content's own, measured
  after the load, so a reviewer sees at once how tall a section grows at
  each width. Before the load the caption shows the width alone.
- **Compared widths show narrowest first** (`320 · 768 · 1440`), whatever
  order `viewports.compare` lists them in: mobile first, as the CSS is
  written. 1.24.0 kept the yaml order.
- **The compared widths persist** in `localStorage` (`sg-preview-compare`),
  as the single width does. 1.24.0 kept compare mode for the session only
  because it depended on the configured widths; the ticked set does not. A
  malformed stored value means no comparison.

## [1.25.0] - 2026-09-29

### Added

- **Component sections by kind (opt-in).** `components: { group_by: kind }`
  in `styleguide.yaml` sorts the sidebar's component sections by the `kind`
  metadata the parser already validates (Blocks, Page sections, Basic
  elements, Parts, Utilities) instead of reading them from `category`.
  `category` becomes the group inside a section. The grid's filter chips and
  tile size and the overview's columns follow the same sections. A component
  without a valid `kind` keeps the rule by category. Without the key nothing
  changes.
- **Syntax highlighting in the Code panel.** The fixture source is
  highlighted as Twig with HTML. The SPA bundles Prism 1.30 (MIT, about
  5 kB gzipped) as a separate file loaded with the first open panel, and
  renders its tokens as text spans, so the source is still never rendered
  as markup. `highlight_source: false` turns it off; nothing for consumers
  to install.
- **Rendered HTML in the Code panel.** A second view, HTML, shows the markup
  the fixture renders, from the new `/api/markup/<kind>/<slug>` endpoint
  (same `show_source` gate as `/api/source`, fetched only when the view is
  opened).
- **Twig, CSS and JS in the Code panel, chosen per project.** Views for the
  entry's own Twig template and its stylesheets and scripts (`css/`, `js/`
  in its folder, tests left out), served by the new
  `/api/files/<kind>/<slug>` endpoint behind `show_source`. The new
  `source_views` key lists the views a catalogue offers (`data`, `twig`,
  `html`, `css`, `js`); absent, it is all but `twig`, so publishing the
  templates is a project's written choice (ADR-0007). A view left out is gone from the
  panel and its endpoint answers 404. A file view appears only when the
  entry has such files.
- **Line numbers in the Code panel.** Numbered lines (not part of a
  selection); long lines wrap under their own number.
- **Repository link (opt-in).** `source_url` with a `{path}` placeholder
  gives the Code panel one link, labelled by the host (GitHub, GitLab, Git),
  to the file behind the open view: the fixture for Data, the entry's own
  template for Twig and HTML. Sent only while `show_source` is on.

### Changed

- **The Code panel is simpler.** The file name and the Copy button are gone:
  the header holds the view switch (Data, Twig, HTML, CSS, JS) and
  the repository link, lined up with the tile's Code button, and a
  selection copies the code (without the line numbers).

## [1.24.0] - 2026-09-27

### Added

- **Overview grid of live previews.** A new SPA route, `/styleguide/grid`,
  shows every component and page as a tile: a scaled live preview, the name,
  and a badge with the number of variant tiles. A filter bar narrows it by
  sidebar section and by text (name, id, aliases); a tile opens the entry.
  The sidebar links to it next to Overview. Previews load only near the
  visible area, at most 6 at a time: against 300 synthetic entries the first
  screen settles with 12 loaded, never more than 6 in flight. The router
  serves the new path like every other SPA route.
- **`overview.default: grid` in `styleguide.yaml`** makes the bare mount
  land on the overview grid, with the address bar left at the mount.
  Without the key (or with `foundations`) the landing stays Foundations. Any
  other value throws at construction.

- **Pages grouped by category (opt-in).** `pages: { group_by: category }`
  in `styleguide.yaml` groups the sidebar's page entries by their `category`
  metadata: one collapsible group per category, ordered by the lowest
  `weight` in the group, then by name. Pages without a category share one
  default group ("Ostatní" / "Other"), placed last so its position does not
  depend on the translated label. The sidebar filter still shows a flat
  list. Any other value throws at construction. Without the key the list
  stays flat.

- **The default variant tile takes its title from `styleguide.twig`.** A
  `title:` in the fixture's own front comment (the annotation a
  `styleguide.<variant>.twig` sibling already carries) now labels the default
  tile instead of the fixed "Default" / "Výchozí". The API emits it as the
  additive field `default_variant_title` (`''` when absent). Without a title
  nothing changes.
- **`variants_order:` metadata key.** A list of variant ids puts those tiles
  first, in that order; the rest keep their file-name order and the default
  tile stays first. The order reaches the SPA through the order of
  `variants` on `/api/*`; the key itself is not emitted. `lint` gains the
  rule `unknown-variants-order`: an id with no `styleguide.<id>.twig`, or a
  value that is not a list. Without the key nothing changes.

- **Compare mode: several widths side by side.** A new optional key in
  `styleguide.yaml`, `viewports: { compare: [1440, 768, 320] }` (2–4 widths,
  each 100–4000), adds a toolbar button labelled with the widths. It shows
  the current entry at every width at once: each iframe renders at its real
  width, scaled into a column sized in proportion to it, so all widths share
  one zoom, and each caption names the width and the zoom. **It composes
  with the variant grid** rather than isolating one tile: every tile shows
  its own strip, one tile per row. We chose that because the use case is
  scanning many layouts at every width; the cost is bounded by
  `loading="lazy"` on every compare iframe, so only the tiles on screen
  load. The width preset and the tile density hide while comparing. A
  malformed list throws at construction. Without the key nothing changes.

- **Search aliases.** A new metadata key `aliases:` (twig front comment or
  `<id>.yaml`) lists other names an entry is found by. A string opens the
  entry; a map `{ name: "Layout 238", variant: grid }` opens that variant
  tile. The ⌘K palette and the sidebar filter match aliases and show the
  matching alias as a second line; the palette gives each variant alias its
  own row. The API emits the key as `aliases: Array<{name, variant}>` on
  `/api/components`, `/api/pages` and `/api/docs`, with a `variant` that
  names no discovered sibling set to `null`. We chose the map over a
  `"<text> → <variant>"` string: a name may contain an arrow, and a map
  needs no parsing. Older versions drop the key, and `lint` does not flag
  it.
- **"Kód / Code" toggle on each variant tile.** It shows the fixture file
  that rendered the tile (`styleguide.<variant>.twig`, or `styleguide.twig`)
  without its leading `{# … #}` annotation, with a copy button. An isolated
  tile shows the same in a drawer under the toolbar. The source comes from a
  new endpoint, `GET /api/source/<kind>/<slug>[?variant=<id>]`.
- **`show_source` in `styleguide.yaml`** decides whether the toggle and the
  endpoint exist. Absent, it is on only when the `auth` constructor callable
  is set: a catalogue without its own gate counts as public, and a public
  catalogue does not publish its templates by default. `true` turns it on,
  `false` or any non-boolean turns it off. Off, the endpoint answers `404`
  like an unknown one, so no source reaches the browser. **Symfony bundle
  hosts** cannot set `auth` and write `show_source: true` once their firewall
  guards the catalogue. Nothing changes for an existing catalogue that sets
  neither key. The rule and the alternatives weighed are in
  [ADR-0006](docs/adr/0006-show-source-off-unless-gated.md).

### Changed

- **Isolating a variant tile adds a browser history entry.** A click on a
  tile header, or on the breadcrumb back to the grid, now pushes the new
  `?variant=` URL instead of replacing the current one. Back returns to the
  grid and Forward isolates the tile again. The deep link itself is
  unchanged: `?variant=<id>` opens that tile, and an unknown id opens the
  full grid.

## [1.23.0] - 2026-09-25

### Removed

- **The Symfony bundle's `prefix` option and
  `StyleguideExtension::SUPPORTED_PREFIX`** (#157). The mount comes from
  `bootstrap.base_url` in `styleguide.yaml` since 1.22. In a minor, not a
  major, on purpose: the option never moved the catalogue. Up to 1.21 it
  accepted only `/styleguide`; in 1.22 it accepted only a value equal to
  `bootstrap.base_url`, which already decided the mount. The one known
  bundle host does not set it, and nothing calls the constant. A host that
  still sets `prefix` gets Symfony's "Unrecognized option" error: delete the
  line. Code that read the constant reads the `styleguide.base_url` container
  parameter, or `MountPath::DEFAULT` for the default.

### Changed

- **`lint` treats an explicit `description: ""` as a decision.** The
  `empty-description` notice now fires only when the key is missing (or not a
  string). A project that leaves a description blank on purpose writes
  `description: ""` and the notice goes away, instead of filler text.
- **`lint` exempts a rendered `kind: part` from the `no-fixture` notice**, as
  it already exempted `kind: utility`. A part renders inside its parent, where
  it is seen and tested; the visual suite skips parts for the same reason. A
  part with an empty `usage` keeps the notice: nothing renders it.

## [1.22.0] - 2026-09-25

### Added

- **`bootstrap.base_url` moves the catalogue** (library mode). Third step of
  #157. `Styleguide::run()` and `handle()` serve at the configured mount,
  for example `/tools/ui`: the SPA, the API, the assets, the renders, the
  back-link and the theme cookie all follow it, and nothing answers at
  `/styleguide` any more. It is the full public path, so a site under
  `/subdir` sets `/subdir/catalogue`. The default stays `/styleguide`.
  The Layer A HTTP smoke (125 checks) and a Playwright suite now also run
  against the fixture at `/tools/ui`.
- **The Symfony bundle and `FrontController` follow `bootstrap.base_url`.**
  Fourth step of #157. The extension reads the mount from the catalogue's
  YAML and publishes it as `styleguide.base_url`; the bundle's routes use
  `%styleguide.base_url%` in their paths, so a host's route import does
  not change. The mount is the path inside the application: Symfony's base
  URL (`/subdir`, `/index.php`) is prepended to every URL the catalogue
  produces, through a new optional `Http\Request::$basePath`. That also
  fixes a catalogue in a Symfony application under a subdirectory, whose
  shell used to request its assets at the domain root.
  `StyleguideKernel`'s cache key now includes `styleguide.yaml`, so a
  production container follows a changed mount.

### Changed

- **Every catalogue URL reads one mount value.** First step of a
  configurable mount (#157). `Router::parse()` takes the mount, and the SPA
  config's `baseUrl`, the foundations asset URLs and the standalone
  back-link in `render-cell.twig` are built from it. The value is still
  always `/styleguide`, so nothing a consumer sees changes.
- **`doctor` reports a catalogue moved off `/styleguide`** as a notice: the
  web server has to route the new mount. An invalid `base_url` is the
  `config` error, in the constructor's words.
- The README and `docs/API.md` described `base_url` as the prefix the router
  matches. It never was; both now say so.
- **The SPA builds every URL from the mount it is served at.** Second step
  of a configurable mount (#157). A new `frontend/src/lib/runtimeConfig.js`
  reads `baseUrl` from `#sg-config` once; the router's history base, the
  API and locale fetches, the iframe sources and the theme cookie path go
  through it. The Vite build is relative (`base: './'`), so `dist/` carries
  no mount path; `Styleguide::dispatchSpa()` makes the shell's two entry
  asset URLs absolute under the mount when it serves it, because a relative
  URL in a shell served at `/styleguide` (no trailing slash) would resolve
  against `/`. At the default mount the served shell is what it was.
  `doctor` reads both the relative and the old absolute asset references.
- An invalid `base_url` throws when the `Styleguide` is constructed, from
  YAML or from a PHP array: `/`, a relative path, an empty or dot segment,
  percent-encoding, non-ASCII, a query or a fragment. It used to be
  accepted and ignored. **A project that set a valid `base_url` other than
  `/styleguide` is now served there** — 1.21's `doctor` said the key did
  nothing, and now it does.

### Deprecated

- The bundle's `styleguide.prefix` option. Set `bootstrap.base_url` in
  `styleguide.yaml`. A given `prefix` must name the same mount, or the
  container refuses to build; it never overrides the YAML.
  `StyleguideExtension::SUPPORTED_PREFIX` is only the default now.

## [1.21.0] - 2026-09-25

### Added

- **`Bridge\Symfony\FrontController` and `Bridge\Symfony\StyleguideKernel`:
  a front controller becomes a call.** A third way to serve the catalogue,
  beside `Styleguide::run()` and the bundle in a full Symfony application.
  `FrontController::run(__DIR__)` boots a micro-kernel with the bundle, and
  the profiler and debug toolbar when debug is on and they are installed.
  `FrontController::isBuiltInServerFile(__DIR__)` hands an asset back to
  PHP's built-in server; `styleguide.yaml`, PHP, dotfiles, `vendor/`,
  `node_modules/` and dependency manifests go to the kernel instead. What stays in the front controller is the
  autoloader search and the `return false` for static files: about 15 lines,
  instead of a kernel copied into every project.

  Debug is off unless the environment asks for it: `APP_ENV`, else `dev` when
  DDEV sets `IS_DDEV_PROJECT=true`, else `prod`. `APP_DEBUG=0` turns it off;
  `prod` never has it. A front controller ships inside a theme, so every
  deployed site serves it, and neither WordPress nor Drupal sets `APP_ENV`.

  The kernel is not `final`. A project that needs more of Symfony subclasses
  it in the front controller and fills `projectBundles()`,
  `configureProject()` and `configureProjectRoutes()`, then passes the class
  to `run()`.

  The kernel keeps the toolbar out of `/styleguide/render/` and keeps the
  profile. Its cache is in a directory private to the PHP user (mode 0700,
  owner checked) under the system temp directory, with debug and non-debug
  apart. The key follows the static directory, the kernel class, the contents
  of the kernel's file and of Composer's `installed.php`, and an optional
  `cacheVersion()`, so a production container never outlives a deploy. Routes resolve through
  `@StyleguideBundle`, so the kernel works wherever `vendor/` is.

  **`vendor/bin/styleguide front-controller:init`** writes the shipped
  front controller (`resources/front-controller.php`) beside
  `styleguide.yaml`, and keeps a different `index.php` unless `--force`.
  **`doctor`** reports an `index.php` whose code uses `Bridge\Symfony\FrontController`
  without `symfony/framework-bundle` installed.

  The bridge now reads the mount path from the container parameter
  `styleguide.base_url` instead of the `SUPPORTED_PREFIX` constant. It can
  still only be `/styleguide`; this is the seam for a configurable mount
  (#157).

  Additive: `Styleguide::run()` and the bundle do not change.
  `symfony/framework-bundle` stays a `suggest`.

## [1.20.0] - 2026-09-25

### Added

- **`Styleguide::renderObserved()` returns a `status` key.** Since 1.18.0
  (#144), `Renderer::render()` carries the HTTP status on its returned
  `Result` instead of setting it via `http_response_code()` as a side
  effect. `renderObserved()` took only `->body` from that `Result`, so a
  caller had no way to tell a failed render (`{{ 1 / 0 }}`, a missing
  fixture) from a successful one — `http_response_code()` observes nothing
  `renderObserved()` itself sets any more. The returned array now carries
  `status: int` alongside `html`/`calls`/`unobservable`; existing callers
  destructuring only the old three keys are unaffected. Fixes
  parisek/definition-kit#89.

## [1.19.0] - 2026-09-24

### Added

- **`og_image: false` opts a project out of the `#og-image` section.** Set it
  explicitly to hide the section on Foundations entirely — the server-side
  audit doesn't run, and no empty-state prompt shows either. A missing
  `og_image:` key keeps the existing behaviour unchanged: the section still
  renders with its empty-state prompt.

## [1.18.2] - 2026-09-23

### Fixed

- **The Symfony bundle serves `/styleguide/` instead of redirecting it.** The
  bundle declared `/styleguide` and `/styleguide/{path}` with `path` requiring
  at least one character, so the prefix with a trailing slash matched neither
  and Symfony answered a `301` — where the library front controller had always
  returned the page. `/styleguide/` is the URL people bookmark and the one the
  SPA's history base is written with.

  One route with an optional trailing-slash placeholder now serves both forms.
  Two routes cannot: Symfony's redirectable matcher answers a trailing-slash
  difference on the first route that nearly matches, without trying the route
  that matches exactly, so whichever is declared second redirects. Making
  `{path}` optional fails the same way from the other side.

## [1.18.1] - 2026-09-23

### Fixed

- **The Symfony bundle now takes the asset base from the request.** `iframe.css`,
  `iframe.js`, `iframe.fonts[]`, the favicon and the logo are rebased onto
  `twig_context.templateUrl`, and the bundle had no way to supply it: that value
  is run truth, so `fromYaml()` refuses it in the YAML, and the DI extension runs
  when the container compiles, where there is no request to read it from. Every
  bundle consumer therefore got an empty base — correct at the domain root,
  silently wrong for a host serving a theme through a rewrite
  (`/wp-content/themes/<theme>/static`) or installed in a subdirectory, with no
  key to correct it.

  The controller now builds the catalogue per request through the new
  `Bridge\Symfony\StyleguideFactory`, passing `Request::getBasePath()` — the
  framework's equivalent of the front controller's
  `rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')`, equal across all four
  deployment shapes. Not `getBaseUrl()`, which keeps the script filename and
  would rebase onto `/index.php/dist/...`.

  `getBasePath()` is also the better value where the two are not equal: behind a
  trusted proxy sending `X-Forwarded-Prefix` it returns the prefix the browser
  actually sees, which the `SCRIPT_NAME` formula cannot know.

  Per-request construction costs about a millisecond against roughly seven for
  the cheapest real request, and it removes shared mutable state from the bundle
  entirely — each request gets its own instance, as the library front controller
  always did. In a worker-mode runtime the instance is reclaimed by PHP's cycle
  collector rather than immediately, because Twig's closures capture it; memory
  is bounded, not leaked.

  The container service is now `styleguide.factory` rather than
  `styleguide.core`. Both were private, so nothing a consumer could reference.

## [1.18.0] - 2026-09-23

### Added

- **`vendor/bin/styleguide doctor`.** Reports what a project's
  `styleguide.yaml` will do at runtime. It checks only what nothing else
  catches: a configured path that does not exist (a `namespaces.*` entry whose
  directory is absent is skipped silently, so a typo there never errors), a
  `dist/` that has lost its `#sg-config` injection point or references an asset
  the build no longer contains, a `base_url` nothing implements, an empty
  catalogue. It also lists every Twig helper on the environment bar Twig's own
  language — the styleguide's own, plus the bundled extras
  (`create_attribute()`, `|typography`, `dump()`, Intl, String) registered when
  their packages are installed — so a consumer writing a helper of the same
  name sees it before Twig locks its extension set.

  A YAML the library refuses is reported as one finding carrying the library's
  own message, and nothing further is checked — every other check needs the
  configuration that call would have produced.

  Same exit codes as `lint`: `0` clean or notice-only, `1` for a warning or
  error, `2` for a usage error. See README § *`doctor`*.

- **An optional Symfony bundle — `Bridge\Symfony\StyleguideBundle`.** The
  catalogue can now be served by a host application's own stack: its routing, its
  security, its access log, its error pages. Enable the bundle, point
  `styleguide.config` at the project's `styleguide.yaml`, import the bundle's
  routes. See README § *Symfony bundle*.

  Nothing enters `require`. `symfony/framework-bundle` and `symfony/http-kernel`
  are `require-dev` plus `suggest`, so a WordPress or Drupal consumer never pulls
  them in.

  The mount point is not configurable. A `prefix` key exists and accepts only
  `/styleguide`; anything else is refused when the container builds. The prefix is
  hardcoded through the PHP router, the Vue router's history base and the asset
  URLs baked into the committed `dist/index.html`, so mounting elsewhere would
  route correctly and then serve a shell that still requests `/styleguide/...`.

  **Security is the host's.** The bundle adds no access control and cannot: `auth`
  is a run-truth key, so `fromYaml()` refuses it and the bundle builds the service
  through `fromYaml()`. Put the catalogue behind a firewall, covering the whole
  prefix — `/api/*`, `/render/*` and `/assets/*` are all under it.

  One difference from library mode: Symfony normalises `Cache-Control` and adds
  `private`, so `/api/*` sends `no-cache, private` rather than `no-cache`.

- **`Parisek\Styleguide\Http\Request` and `Http\Result`.** The first leaf of a
  request-in, result-out seam. `AssetServer::serve()` returns a `Result` — a
  status, headers, and a body that is text or a file path — instead of calling
  `http_response_code()`, `header()` and `readfile()` itself. `run()` emits it,
  so its output is unchanged.

  A file body stays a path rather than being read into memory, so a caller can
  stream it. `If-None-Match` is a parameter now instead of a read of `$_SERVER`,
  which makes the conditional request testable and lets a host application pass
  its own header. `Request` carries four values, not a path: cookies hold the
  iframe theme fallback, `Sec-Fetch-Dest` can turn an SPA route into a render
  route, and `If-None-Match` decides a `304`.

  The five `/api/*` endpoints return a `Result` too, via `Result::json()`,
  which carries the `Content-Type` and `Cache-Control: no-cache` pair all of
  them send. Those headers had no test before — PHP's CLI SAPI never populates
  `headers_list()`, so the header half of five endpoints was asserted nowhere.

  `Renderer::render()` returns a `Result` too, which is where it matters most:
  its `404` and `500` were set with `http_response_code()` from inside the
  method, so a caller holding the returned HTML had no way to learn which
  status belonged to it. The status travels with the body now.

- **`Styleguide::handle(Http\Request): ?Http\Result`.** Handles a request and
  returns its response, writing nothing and ending nothing. `null` means the URI
  does not belong to the styleguide and the caller should carry on with its own
  routing.

  This is what a host application needs. `run()` reads superglobals, writes the
  response and calls `exit` — right for a front controller, unusable from a
  Symfony controller, which has to return a response and cannot have the process
  ended underneath it. `run()` is now a thin adapter over `handle()`, so its
  behaviour is unchanged and there is one implementation rather than two. See
  `docs/API.md` § PHP API for the controller shape.

- **`Parisek\Styleguide\CorruptBuildException`.** Thrown when `dist/index.html`
  is present but has lost its `#sg-config` injection point. A distinct type so
  `run()` can set a `500` for exactly this failure and nothing else — every
  other throw propagates with the response code untouched, as before. Extends
  `RuntimeException`, so existing `catch (\RuntimeException)` keeps working.

- **`uniqueId()`'s collision bag is scoped to one render** instead of to the
  environment's lifetime. Ids only ever need to be unique within a single
  rendered document, and a `Styleguide` reused behind `handle()` would otherwise
  have grown that array for the life of a worker, once per call. Nested renders
  still share the bag — they produce one document.

- **`Parisek\Styleguide\Twig\StyleguideTwigExtension` and `StyleguideRuntime`.**
  The bundled Twig helpers are declared once, in an extension that holds no
  mutable state, with everything a request can move — the render observer, the
  active `Renderer`, the resolved locale, the minted-id bag — in a Twig runtime
  resolved lazily through a runtime loader.

  This gives a consumer whose Twig environment is already initialised a way to
  register the helpers themselves, before anything reads from it. Until now
  that case could not be recovered from: the package registers at construction
  time, Twig refuses once the extension set is closed, and the result is either
  a `LogicException` naming the wrong culprit or — when every extension is
  already present — the silent loss of every helper. See README § *If your
  environment is already initialised*.

  Library-mode wiring is unchanged. The helpers are still registered one name
  at a time through the tolerant path, so a host's own `__()` still wins.

### Changed

- **Breaking for a narrow case: constructing `Styleguide` against an
  already-initialised Twig environment is now refused instead of succeeding
  emptily.** Such a consumer previously got a `Styleguide` with none of its
  helpers registered, plus a line per lost helper in `error_log()` — written
  after the response had been served, into a file nobody watches. The first
  symptom was an opaque Twig error far from the cause. The refusal lists what
  was lost and points at the fix, which only exists as of this release (see
  *Added*): register `StyleguideTwigExtension` before anything reads from the
  environment.

  The discrimination does not read Twig's message. Twig raises one exception
  class both for a duplicate name and for a closed environment, and matching
  the text would let an upstream copy edit start crashing consumers over an
  ordinary collision — the fragility commit 494cbc7 removed on purpose.
  Instead the package remembers which environments it has already registered
  on, in a weak map, so a second construction recognises its own footprint.
  Nothing is added to the environment and nothing initialises it. A host's own `__()`
  still wins, and constructing twice against one environment still works.

- **`Renderer` no longer registers `styleguide_data()` itself** when given a
  `StyleguideRuntime`. The runtime owns the function and `Renderer` announces
  itself around each render, so it still resolves against whichever fixture is
  rendering at call time. A `Renderer` built without a runtime — including
  every direct `new Renderer($twig, $context)` caller — is untouched.

### Fixed

- **`AssetServer` no longer serves files from a sibling of the asset root.**
  The containment check compared the resolved path against the root with a
  bare `str_starts_with()`, without a separator, so a directory whose name
  merely extended the root's passed it: for root `dist/`, a request resolving
  into `dist-old/` or `dist.bak/` was served. Plain traversal was never
  affected — `../composer.json` fails that prefix test honestly — so only a
  same-prefix neighbour of `dist/`, such as a leftover of a manual deploy,
  was reachable. The check now requires a directory separator, matching
  `PathGuard`.

  (Listed here, not under 1.17.0: the pull request merged after that tag, and
  the squash landed its entry under the release header by accident.)

## [1.17.0] - 2026-09-17

### Added

- **The source language shows up in the locale switcher.** The msgids are
  written in one language (English on every fleet project), and that language
  never has a `.mo` of its own, so the switcher could never offer it and
  `?locale=` could never select it: a project with `cs_CZ.mo` alone showed no
  switcher at all. New config key `source_locale` (also `bootstrap.source_locale`
  in `styleguide.yaml`), default `en_US`, lists it next to the discovered
  catalogues and renders it with the msgids unchanged. A real `.mo` of the same
  code wins. `null` (or an empty string in YAML) opts out.

  The source locale is resolved **last**: a discovered catalogue wins an
  exact match, a prefix match and a case-insensitive name clash. So a project
  with `en_GB.mo` and `default_locale: en` keeps resolving `en` to `en_GB`
  instead of hitting an ambiguity error, and an `en_us.mo` replaces the
  synthetic `en_US` rather than sitting beside it. A source locale the
  catalogues would answer instead (a bare `en` beside `en_GB.mo`) is not
  listed at all — an unreachable switcher entry is worse than an absent one —
  and a value the render route would refuse fails at construction time
  rather than shipping a dead entry.

  Consumer-visible: a project with `translations_path` and one catalogue
  gets a two-entry switcher (e.g. `CS` / `EN`) — unless it opts out, already
  ships a catalogue of the same code, or names a source locale the
  catalogues answer instead. The empty `en_US.mo` workaround is no longer
  needed.

### Changed

- **Symfony 6.4 is now the lowest supported line.** `symfony/twig-bridge` and
  `symfony/var-dumper` drop `^5.4 || ^6.2`, and `symfony/yaml` drops `^6.0`.
  6.0 and 6.2 are end of life, 5.4 gets security fixes only, and CI tested
  none of them. The constraints are now `^6.4 || ^7.0 || ^8.0`. 6.4 stays: it
  is the LTS line, with security fixes until November 2027. The test suite
  passes on symfony 6.4.0 and on 7.4.

## [1.16.2] - 2026-09-14

### Fixed

- **A note in a partial no longer breaks as YAML.** A template under an
  underscore-prefixed directory (`page/_partials/header-absolute.twig`) has no
  metadata block, so its explanatory comment is the first one in the file. The
  runtime and `styleguide lint` parsed that prose as YAML and reported
  "Unable to parse at line 1", quoting it, in a file whose Twig was fine. In a
  partial, the first comment is now metadata only when it opens with `name:`.
  A broken `name:` block still fails, and a template outside a partial
  directory is parsed as before.

## [1.16.1] - 2026-08-24

### Fixed

- **A manifest-resolved `iframe.js` is no longer cache-busted.** 1.16.0 made
  `iframe.js` resolve through the Vite manifest, but `render-cell.twig` still
  ran the result through `|cachebust` — so an already content-hashed filename
  got `?v=<mtime>` appended and the browser saw two URLs for one file. The
  chunk that imports the entry names it without a query, the shell named it
  with one, and the whole bundle was fetched and parsed twice on every preview
  load (measured on tailwind-base: 120879 B each). `resolveIframeEntry()` now
  flags a manifest-resolved entry and the template skips the filter. The flag
  is set only when the built filename actually carries a content hash —
  manifest-resolved is not the same as hashed, and a consumer that keeps
  `entryFileNames: 'script.js'` while still emitting a manifest must go on
  being cache-busted.

## [1.16.0] - 2026-08-17

### Fixed

- **`iframe.js` now resolves through the Vite manifest**, so a consumer whose
  build hashes its JS entry keeps a working styleguide. `styleguide.yaml` names
  a logical `/dist/js/script.js`; once the entry carries a content hash that
  file does not exist and the iframe loads **no JavaScript at all** — silently,
  because the shell still renders and the missing script is a 404 nobody
  watches.

  The yaml keeps the logical name on purpose: the hash changes on every build,
  so a yaml holding it is stale the moment anyone rebuilds without re-running
  `sync-styleguide`. One place knows the hash — `dist/js/.vite/manifest.json`
  beside the bundle — and it is keyed by the Vite input path, the same key
  `StarterBase::ENTRY_MANIFEST_KEY` uses in `parisek/timber-kit`.

  **Backwards compatible by construction.** No `static_path`, no manifest, a
  manifest that does not name this entry, or a named file that is not on disk —
  every one leaves the configured path untouched. A theme that has not rebuilt
  behaves exactly as before.

  Only the logical entry is rewritten, only for root-relative URLs, and the
  query and fragment survive the substitution: a remote bundle
  (`https://cdn.example.com/…`), a sibling bundle (`/dist/js/admin.js`,
  `/dist/js/main.js`) and a directory URL are all left alone.

## [1.15.0] - 2026-08-14

### Changed

- **The sidebar locale switcher is now a dropdown.** It used to render every
  discovered catalogue as a `·`-separated row of raw codes (`cs_CZ · en_US
  it_IT pl_PL sk_SK`), which ran out of the 288px sidebar at five locales and
  had no answer at all for a project that ships fifteen. The footer now shows
  a single short code (`CS`) and opens a scrollable list on click.

  The panel drops **upward** — the switcher is pinned to the bottom edge of
  the sidebar, so there is never room below it — and caps its height at
  `min(60vh, 20rem)`, so a long list scrolls inside the panel instead of
  running off the top of the viewport.

  Each entry is labelled with the language's own name (Čeština, Polski,
  日本語) from a map the package ships, alongside the raw catalogue code so a
  developer can still tell which `.mo` file a row belongs to. A code the map
  does not know is shown verbatim rather than as a placeholder.

  A project that discovers **one** catalogue (or none) now renders no switcher
  at all, where it previously rendered a lone code as a button that switched
  nothing.

  What a click does is unchanged: chrome UI strings still fall back to English
  outside the chrome's own `cs`/`en` set, the content locale still switches,
  and the choice still persists under the same `sg-locale` key.

## [1.14.0] - 2026-08-11

### Added

- **`maintenance:render --check`** reports whether the committed outage screen
  still matches the templates and translations it was rendered from. Exit `0`
  current, `1` stale. It writes nothing and needs no built stylesheet, so it
  runs in CI with no Node and no build step.

  The render now writes a fingerprint into the file (`<!-- @screen-fingerprint
  … -->` after `</html>`), computed over the maintenance component and page
  templates, the `.mo` catalogue for the rendered locale, the document shell,
  and `MaintenanceRenderer::RENDERER_VERSION` — the last so that a package
  upgrade which changes the shell cannot leave every committed screen looking
  current while rendering differently.

  **The compiled stylesheet is deliberately excluded.** A fingerprint over the
  output would go stale on every unrelated CSS change and make the check a
  chore every pull request pays. The trade: a design-token change that alters
  the screen's colour or type does not invalidate the fingerprint — re-render
  after touching tokens. A file rendered before this release carries no
  fingerprint and is reported stale rather than passing, because "cannot tell"
  and "fine" are different answers.

## [1.13.1] - 2026-08-11
### Fixed

- **`maintenance:render` left `@font-face` in the artefact on any Tailwind
  build.** The scanner that locates the at-rule honoured backslash escapes
  only inside strings, not outside them. CSS escapes identifiers too, and
  Tailwind leans on that: `content-[""]` compiles to the selector
  `.before\:content-\[\"\"\]`, whose quotes are escaped characters rather
  than delimiters. One of them opened a string that ran to the end of the
  file, so every `@font-face` after it went unseen — and shipped inside a
  document whose entire contract is that it requests nothing.

  Found by rendering a real project's stylesheet after 1.13.0 was released,
  not by the suite: every fixture was hand-written and none carried an
  escaped selector. The regression test uses the shape from that build.

## [1.13.0] - 2026-08-11
### Added

- **`styleguide lint` can accept expected findings, and says so out loud.**
  The linter had no ignore mechanism, and its exit code is the only thing a
  consumer's CI can gate on. Any project carrying a legitimately flagged
  template — a component rendered only inside one flow, so nothing demos it
  standalone — therefore exited `1` on a clean tree, forever. The gate stops distinguishing anything, so it
  gets dropped from CI or wrapped in a project-local filter script; both were
  observed downstream before this landed.

  Entries live in `<templates>/.styleguide-lintignore.yaml` (auto-discovered)
  or a file named by `--ignore=<path>`:

  ```yaml
  ignore:
    - file: component/legacy-embed/*
      rule: no-fixture
      reason: rendered only inside the checkout flow, nothing to demo standalone
  ```

  Four guards keep the list from becoming a place where checks go to die
  quietly: `reason` is required; an entry is always scoped to one rule, so
  there is no "mute this rule everywhere" that would also hide the next
  occurrence; an entry matching nothing reports itself as `stale-ignore` (and
  that finding cannot itself be suppressed); and every run announces
  `N finding(s) suppressed by the ignore list.` on STDERR, so a hidden finding
  never looks like an absent check. Both output formats are unchanged.

  A malformed or missing `--ignore` file exits `2` — a usage error, distinct
  from `1` ("findings present"). Silently ignoring nothing would recreate the
  problem one level up, and a typo would read as a lint regression in the
  templates rather than in the ignore file.

  `stale-ignore` is judged only against the types a run actually walked.
  `lint --type=component` never reads page or doc templates, so every page and
  doc entry matches nothing there — reporting those as stale would tell the
  reader to delete entries that are doing their job. An entry whose first path
  segment is itself a pattern can reach any type, so it is still judged: a
  false notice is untidy, but an entry nothing ever checks is how the list
  rots.

### Added

- **Offline outage render** — `styleguide maintenance:render` writes the
  project's maintenance screen to one self-contained HTML file
  (`<templates_path>/component/maintenance/maintenance.html` by default —
  beside the component it renders, so the committed artefact and its template
  share a listing) for a CMS drop-in to serve while the CMS is down. A fallback screen is needed exactly when the CMS
  cannot render one: WordPress reads `.maintenance` before plugins and theme
  load, and reaches `wp-content/db-error.php` with no database at all. The
  command takes its whole configuration from `styleguide.yaml` — `bootstrap:`
  for the paths and the catalogues, `iframe.css` for the stylesheet to inline
  — so nothing is restated on the command line. The stylesheet is inlined,
  every `@font-face` rule is stripped, and the shipped shell references no
  script and no font: the file must reach for nothing while the site is down.
  The project supplies `page/maintenance/maintenance.twig`; its absence fails
  the command rather than writing a document with an error banner in it. A
  project needing different markup ships its own
  `<templates_path>/maintenance-document.twig`. On any failure nothing is
  written, so a stale but working file survives. Also available without the
  CLI as `Parisek\Styleguide\MaintenanceRenderer`. See `docs/API.md`
  § Offline outage render. Refs portadesign/tailwind-base#569.
- **`Styleguide::renderTemplate()` / `hasTemplate()`** — the narrow public
  primitives behind offline renders: render an arbitrary template on the
  configured environment, and probe whether a template name resolves.
  `renderObserved()` cannot serve that case — it renders a catalogue entry and
  records a call trace, while an offline render needs neither.

- **Locale switching** — `translations_path` config key (constructor array and
  `bootstrap.translations_path` in `styleguide.yaml`) points at a directory of
  compiled `.mo` catalogues. When set, `__()`/`_x()`/`_n()`/`_nx()` become real
  gettext-backed translators (pure-PHP `.mo` reader, no new Composer
  dependency) instead of identity stubs — a consumer that pre-registers its
  own translator (e.g. WordPress's real `__()`) is unaffected, exactly as
  before. The render endpoint (`/styleguide/render/<kind>/<slug>`) accepts an
  additive `?locale=<code>` query param selecting the catalogue for that one
  render — content strings AND `<html lang>`/`langcode`, one switch for both;
  absent → `default_locale`, i.e. unchanged behaviour. A bare two-letter code
  resolves to the one discovered catalogue whose filename starts with it;
  ambiguity (`pt` matching both `pt_BR.mo` and `pt_PT.mo`) is a `400` naming
  the conflict rather than a silent pick. The SPA's existing chrome language
  switcher now also drives the iframe's `?locale=`, so machine consumers of
  the render URL (visual-regression harvesters, screenshot scripts) see the
  same locale a human toggling the switcher sees. **Cache consequence:** a
  render URL now returns different content per `?locale=` — any cache in
  front of the styleguide must include `locale` in its key, same as
  `?theme=`/`?variant=`. On the SPA side, the switcher's choice now persists
  per-visitor across page loads via the chrome switcher's own `sg-locale`
  localStorage key — one visitor choice drives both the chrome strings and
  the rendered content, and a value written under the earlier
  `styleguide:locale` key is migrated on first read. Precedence is the SPA's
  own `?locale=` query param, then the stored value, then
  `bootstrap.default_locale`; a stale stored value (catalogue
  renamed/removed) falls back to the YAML default and clears itself. The
  stored value is mirrored in a module-level ref, so a switcher click updates
  the preview immediately instead of waiting for the next navigation. This
  layer is entirely client-side — the server never reads localStorage, so a
  direct render request with no `?locale=` always resolves to
  `default_locale` alone, keeping `visual:harvest`/`visual:compare` captures
  reproducible. An empty `msgstr` — gettext's own encoding of "not
  translated", which every compiler emits for a skipped string — falls back
  to the source string rather than rendering as nothing; the catalogue audit
  (`entries()`) still reports missing and empty separately, so the
  translation gap stays visible without the label disappearing from the page
  while it is open. See `docs/API.md` § Locale switching and the design doc
  referenced there.

## [1.12.0] - 2026-08-09

### Added

- **`Styleguide::fromYaml(string $path, array $overrides = []): self`** — loads
  project config from `styleguide.yaml`'s new `bootstrap:` section instead of a
  hand-written PHP array, so `static/index.php` and any other consumer that
  renders the same project (e.g. a CLI fixture-coverage audit) share one
  declaration instead of each restating it. Layered on top of the array
  constructor, which is unchanged — `Styleguide::__construct()` still takes the
  same config array it always has, and `fromYaml()` just builds one and hands
  it over.

  `$overrides` is the run-truth boundary: what's true about the *project*
  (paths, locale, routes) belongs in the YAML; what's true only about *this
  run* (`templateUrl`, a pre-built `twig` environment, `auth`, …) can only
  arrive via `$overrides`. The boundary is enforced, not just documented:
  writing a run-truth key into `bootstrap:` (the exhaustive list is in
  `docs/API.md` § YAML schemas → `bootstrap:` — **Forbidden keys**, not
  repeated here) throws `\InvalidArgumentException` naming the key, rather
  than the key being silently dropped or (in `templateUrl`'s case) silently
  honoured. A genuinely unrecognised key is still tolerated,
  for forward compatibility with a later schema — only this fixed,
  known-forbidden set is refused. `twig_context` is merged key-by-key rather
  than replaced wholesale, so an override supplying only `templateUrl`
  doesn't discard the YAML's own `homeUrl`/`frontPageUrl`/`langcode`.
  Relative `bootstrap.*` paths resolve against the YAML file's own directory,
  not the caller's `__DIR__` or cwd — the same file produces the same absolute
  paths whether read over HTTP or from a CLI script invoked from anywhere.
  A present-but-wrongly-typed optional key (`base_url: []`, `twig_context:
  bad`, a non-string `namespaces` entry) also throws, naming the key,
  instead of being coerced or quietly falling back to the constructor default.

  `bootstrap:` is a new, standalone top-level YAML key, deliberately kept
  outside every section `sync-styleguide` already regenerates — an unaware
  generator that round-trips unknown keys (as it already does for `project:`)
  cannot destroy it. See `docs/API.md` § YAML schemas → `bootstrap:` for the
  full key reference and the generator-safety note, and consult
  parisek/styleguide#119 for the design history.

  **Consumer action required:** existing projects keep working unchanged with
  the array constructor. Adopting `fromYaml()` means adding a `bootstrap:`
  section to `styleguide.yaml` (by hand, or by teaching `sync-styleguide` to
  populate it from `static/index.php`) and switching the entry point to call
  `Styleguide::fromYaml()` instead of `new Styleguide([...])`.

## [1.11.0] - 2026-08-09

### Added

- **`Styleguide::renderObserved(kind, slug, variant?)`** — renders a fixture and
  returns the HTML together with the `component_*` calls it produced. Each call
  carries the component name, the argument hash **as passed** (unflattened,
  uninterpreted), the originating fixture, and its position in the call structure
  (`direct`/`nested`, plus the parent). A consumer previously had to reach into
  `Renderer`'s private state by reflection and win a Twig function-name
  registration race to learn any of this.

  The trace is a return value rather than a hook, deliberately: a hook leaves it
  a side effect of correct wiring, and a consumer that wires it wrong gets an
  empty trace — indistinguishable from a clean project.

  Arguments are raw on purpose. While calibrating the first consumer, the
  semantics of flattening them changed four times; each was a one-file edit
  there rather than a release here plus a bump in two projects. The package
  reports what happened; what counts as a defect belongs to rules that move
  faster than a package can.

  The result also **declares calls it cannot observe**:
  `{% include '@component/x/x.twig' %}` bypasses recording entirely, because
  `component_*` is a function that can be wrapped while `include` is a tag
  compiled into the template class. Capturing those is out of scope; declaring
  them is not — a blind spot the tool announces costs one line of output, one it
  does not know it has produces a confidently wrong report.

  Observation **refuses** when a consumer-supplied environment already registered
  `component_*`/`page_*`, naming the collision and the remedy. `run()`'s HTTP
  path keeps tolerating those registrations exactly as before; only observation
  refuses, because only observation is wrong without them.

- **`Styleguide::inventory()`** — components, pages, docs and their variants in a
  stable order. Consumers that glob for fixtures themselves restate naming rules
  this package owns (`styleguide.<variant>.twig`, the underscore segment that is
  never a variant), which works until the package grows another shape and then
  silently skips fixtures nobody knows exist.

- **`Styleguide::componentDirectories()`** and
  `ComponentParser::listDirectories()` — component identities with a
  `hasTemplate` flag, independent of whether a fixture renders them. `inventory()`
  lists only what renders, so a component with no `styleguide*.twig` never
  appears in it — which is exactly the "never rendered" case a coverage check
  exists to catch. Reported by the first real consumer; one call answers both
  "what exists" and "does it have a template", so nothing has to glob.

### Fixed

- **`Renderer` now restores the outer fixture context** instead of resetting it
  to `null` when an inner render finishes. Ordinary exceptions already unwound
  correctly; re-entrancy did not.

- **`ComponentParser::parseAll()` has a total order.** Weight and display name
  left equal pairs to filesystem traversal order, and `Collator` availability
  changed the comparison itself, so a caller asserting determinism could not.
  Ties now break on id. This can reorder previously-ambiguous pairs.

## [1.10.2] - 2026-08-06

### Fixed

- **`merge_resizer()` now reports the argument it silently annihilates.** A
  non-final argument keeps only its media-queried variants, and the last tuple
  of a `|resizer` call never gets a `media` (it is the unconditional `<img>`
  fallback). Both rules are correct alone; together they mean a **single-tuple**
  non-final argument contributes nothing and is dropped whole:

  ```twig
  merge_resizer(
    content.image|resizer(['900', '', '', 'center']),        {# dropped entirely #}
    content.image_mobile|resizer(['1439', '', '', 'center']),
  )
  ```

  Nothing threw, nothing logged — the desktop layer just disappeared and the
  mobile image served every breakpoint up to 1920px wide. Downstream this reads
  as a CSS sizing bug, so the search starts nowhere near the template at fault.
  Such an argument is now reported via `error_log()` by position, with the fix
  (give it at least two tuples, maxWidth on the non-final ones).

  The returned candidate list is **unchanged** — this adds a diagnostic only
  (`error_log()` is itself a new side effect during rendering; the markup is not).
  Legitimate quiet cases stay quiet: `null` arguments, empty-array arguments,
  well-formed multi-tuple calls, and a non-final argument that keeps its
  media-queried variants while losing its fallback — that last one is the
  function's documented contract, not a mistake.

  The argument is named by its position in the **original** call. Arguments are
  re-indexed by the null-dropping filter before the check runs, so a naive count
  would report `merge_resizer($a, null, $bad, $fallback)`'s third argument as the
  second.

### Documentation

- `docs/API.md` described `merge_resizer` as `merge_resizer(image, mode, …tuples)`
  and typed it a *filter*. It is a variadic *function* taking one `|resizer`
  output per viewport layer, and it has no `mode` parameter. Corrected, and given
  its own § contract section covering the positional asymmetry, the
  at-least-two-tuples rule, and worked ❌/✅ calls.

## [1.10.1] - 2026-08-05

### Fixed

- **A `render: chrome` component could grow its preview until the browser died.**
  Such a component declares `body { min-height: 200vh }` so sticky/fixed chrome
  has scroll-room, while both preview surfaces sized their iframe from the
  measured content height. That defines the two heights in terms of each other,
  and the loop ran until the element hit the browser's 2^25px clamp:

  ```
  variant grid:   620 x 33,554,400 px per tile   (83,215 megapixels over four tiles)
  single preview: 820 x 33,554,400 px            (Custom-width mode)
  ```

  The renderer process died — downstream this was reported simply as "the browser
  crashes on this page". Only the paths with no canonical preset height were
  affected (Full, and fixed-width/Custom-width presets); a preset carrying its own
  height never consulted the measurement and never diverged.

  Both surfaces now pin such an entry to a fixed viewport height and let the
  iframe scroll internally, which breaks the cycle at its source rather than
  damping it. `min-height: 200vh` is unchanged: once the viewport is fixed, `vh`
  is well-defined, so the scroll-room stays — and the variants now demo more
  honestly than before the bug existed, since previously nothing scrolled inside
  a tile at all.

  Also added a defensive ceiling on any measured content height. It is not what
  fixes the loop; it means a future feedback path degrades into a conspicuously
  tall pane someone reports rather than a dead tab. Exceeding it truncates
  nothing — the iframe keeps its whole document and scrolls.

## [1.10.0] - 2026-08-05

### Changed

- **`|typography` now typesets per language.** The bundled `TypographyExtension`
  is registered with a locale resolver built from `default_locale`, so
  `|typography` applies the resolved language's quote/dash/spacing conventions
  (via `parisek/twig-typography` >= 1.3's per-language layer) instead of only
  the house policy. No config changes needed — `default_locale` already drove
  `<html lang>` and the `langcode` value handed into every render's Twig
  context, and now does the same job for typography. Bumped the
  `parisek/twig-typography` floor to `^1.3` — the
  first version whose constructor accepts a resolver; older 1.x versions
  silently ignore the extra constructor argument (PHP allows excess
  arguments to user-defined constructors) rather than erroring, so without
  the floor bump a project could sit on an old 1.x with no per-language
  typesetting and no signal that anything was missing.

## [1.9.0] - 2026-08-05
### Added

- **`styleguide_data()` can read another fixture's sidecar.** Its argument is now
  a path whose segment count selects the shape:

  ```twig
  styleguide_data()                          {# own default set — unchanged #}
  styleguide_data('gallery')                 {# own named set — unchanged #}
  styleguide_data('component/header')        {# another fixture's default set #}
  styleguide_data('component/header/dark')   {# another fixture's named set #}
  ```

  Because `/` is illegal inside an id or a set name, a one-segment reference is
  unambiguously a set name in the current directory — an existing call that
  resolved before still resolves to the same file. See `### Changed` for the two
  inputs whose handling did move.

  This supersedes the previous "no cross-component lookup" rule. That rule left
  fixtures with only one way to share demo data — an `{% include %}` data
  partial — which cannot export variables to its caller and therefore
  accumulates every consumer's data in one file; a downstream project's had
  reached 1147 lines while the component owning that data held none of it.

  Validation is whitelist-only (closed kind set, `^[a-z0-9-]+$` per segment with
  the `D` modifier, plus a `PathGuard` containment check), so no separator,
  traversal segment, trailing newline or symlink escape reaches the resolved
  path.

### Changed

- **`styleguide_data()` rejects a `/`-containing argument as an invalid
  *reference* or *kind* rather than an invalid *set name*.** Still a
  `RuntimeException` for anything that stays refused; only the message differs.
  Tests matching on the old wording need updating.
- **A set name with a trailing newline no longer resolves.** PCRE's default `$`
  matches before a final newline, so `styleguide.data-gallery\n.yaml` was
  reachable; the `D` modifier closes that. A deliberate narrowing — the
  documentation already claimed the stricter rule.

## [1.8.3] - 2026-08-04
### Fixed

- **`styleguide lint` no longer reports templates inside underscore-prefixed
  directories as `unindexed`.** `_partials/` is the near-universal convention for
  "included by something else, not an entry in its own right" — the same meaning
  Sass gives `_file.scss` and Jekyll `_includes/`. The suppression covers any
  metadata without a `name:` key: an absent comment and a mapping that simply
  lacks the key alike.
  Such a template has no `name:` because it was never supposed to have one, so
  the catalogue excluded it correctly and the linter then reported that correct
  exclusion as a **warning**, asking the author to fix a file behaving exactly as
  intended. Found on a downstream project where the only two warnings in the
  whole report were its shared header and footer partials.

  **Scoped to the missing-name case only, and deliberately not to the walk.** A
  first attempt skipped underscore directories in `ComponentParser::parseAll()`
  as well, for symmetry. Review caught that this silently removes a partial that
  *does* carry a `name:` from the catalogue and from `/api/components` — a
  runtime behaviour change dressed as a lint fix, and not a patch-level one. Such
  a component is still catalogued and still linted by every other rule; only the
  `unindexed` finding is suppressed, and only where there is no name to index by.

  Directory rule, not a filename one: `_foo.twig` beside real components is not
  an established convention here, and dropping a file over a leading underscore
  in its own name would be a surprise.

## [1.8.2] - 2026-07-30
### Fixed

- **The iframe's `<body>` safety-net background no longer defeats
  `iframe.body_class`.** The rule was unlayered, so it beat any consumer
  `bg-*` utility regardless of specificity — the class landed on `<body>` in
  the DOM while the computed colour stayed the net's, which made the symptom
  hard to trace. Moved into `@layer base`: the net still paints when nothing
  opposes it, a consumer utility now wins, and a consumer's own unlayered
  `body {}` keeps winning — the behaviour the surrounding comment already
  promised. Surfaced downstream as a styleguide footer rendering on white
  while page content was cream.

## [1.8.1] - 2026-07-30
### Added

- **`GET /styleguide/api/health` declares what it actually checked** —
  `"checked": "metadata"`. Additive; existing readers of `warnings`/`counts`
  are unaffected.

  The endpoint is called *health* but only parses metadata, and a template
  whose **body** has a fatal Twig error still parses its metadata fine. It is
  therefore counted as a healthy component while every render of it fails.
  Downstream, `warnings: []` alongside a full component count was read as "the
  catalogue is fine" for days while eleven templates rendered nothing.

  **No compile check was added, not even behind a flag.** Since 1.8.0 a broken
  template makes `/render/component/<id>` return 500 with the real Twig error,
  so sweeping the render endpoint IS the check — and it is strictly stronger
  than compiling, because it also catches a missing partial, a runtime failure
  and the "template not found" alert fallback. A weaker duplicate behind an
  opt-in flag would just be a diagnostic nobody switches on. README gained the
  nine-line sweep as § *CI smoke test* (~9 s on a 66-component project, no
  browser, no build).


## [1.8.0] - 2026-07-30
### Added

- **`styleguide lint` reports catalogue entries that nothing renders
  (`no-fixture`).** A component with no `styleguide.twig`, no variant sibling
  and no `styleguide:` key parses perfectly — so every existing metadata rule
  passes it — and then shows an empty frame in the sidebar. No preview, no
  visual baseline and no behavioural test can reach it, and nothing anywhere
  said so. Found nine such entries in one downstream project, one of them a
  page.

  Fixture detection follows the runtime exactly: `isset()` on the `styleguide:`
  key (a bare `styleguide:` with no value is not a fixture there, and
  `array_key_exists()` would have silently exempted the component), and the
  strict canonical variant-filename pattern rather than the looser one the
  catalogue walk uses to *exclude* fixtures — `styleguide.WIDE.twig` is
  excluded from the walk but is not a canonical variant, so that component
  really does render nothing.

  Notice, not warning, and `kind: utility` is exempt outright: a utility
  renders whatever it is handed, so it has no stable appearance a demo page
  could pin (its fixture-less state is correct, not a gap). Structural partials
  a project keeps as catalogue entries are a judgement call rather than a
  defect, so the rule informs and never fails a build — a rule that broke CI
  over either would be the first one consumers switch off.

### Fixed

- **`styleguide lint` reads a component's `<id>.yaml` when it has one, like the
  runtime does.** `Cli\Linter` called `parseTwigComment()` directly, while
  `ComponentParser` resolves metadata through `readComponentMetadata()`, where a
  sibling `<id>.yaml` wins over the twig front-comment.

  That is not a subtle inconsistency once a project starts migrating. ADR 0007
  retires the front-comment **per component** as its `<id>.yaml` lands — so from
  the first migrated component onward, the two sources disagree by design, and
  the twig file's leading `{# … #}` is just an ordinary code comment. The linter
  parsed it as YAML anyway. Downstream, completing the migration for 29
  components produced 29 phantom `metadata-yaml-invalid` errors, each one a
  correct code comment being read as a broken metadata block, on components the
  catalogue was serving perfectly.

  The linter now goes through `readComponentMetadata()` (made `@internal`-public
  for this), so every rule sees the same document the catalogue does, and
  findings are attributed to the file the metadata actually came from —
  pointing an author at `<id>.twig` for a value authored in `<id>.yaml` sends
  them to edit a document the catalogue ignores.

  Two new rules cover the blind spots that adopting the runtime's precedence
  would otherwise have created:

  - **`sidecar-yaml-invalid`** (error). `readComponentMetadata()` swallows a
    malformed `<id>.yaml` and falls back to the twig comment. That is right for
    the renderer — one bad file must not blank a component — but it means the
    *canonical* document can be broken while the component renders perfectly
    and nothing says so. Reported on the `.yaml`.
  - **`redundant-twig-metadata`** (warning). Both documents present and the
    sidecar winning means the twig front-comment is dead: editing it changes
    nothing, silently. ADR 0007 says the template keeps only its render code
    once the sidecar lands. Downstream this state had already produced three
    components whose corrected descriptions lived in the dead block and had
    never been visible. Reported on the `.twig` — that is the file to edit.

  An ordinary leading code comment does not trigger the second rule: the check
  requires the comment to parse as a YAML mapping carrying `name:`. Reporting
  prose about the markup would be the mirror of the bug being fixed.

- **A broken component template no longer reports itself as a missing one.**
  `component_*()` / `page_*()` wrapped both the template load AND the render in
  `catch (\Throwable)`, so every failure produced the same output: the alert
  component saying *"template not found"*, returned normally — HTTP 200.

  A template with a fatal Twig syntax error was therefore indistinguishable
  from a file that is not there. The real parser message went only to
  `error_log`, and `Renderer::render()`'s 500 path — added in 1.6.0 precisely
  so that *"a health check or CI smoke test polling `/render/component/<id>`"*
  cannot see success for a broken component — could never fire, because the
  throw was swallowed one layer below it.

  Downstream (portadesign/tailwind-base, 2026-07) eleven templates shipped that
  way for days. HTTP 200, no console error, no failed request, and the
  components stayed in the catalogue (discovery reads only the leading `{# #}`
  block and never tokenizes the body) — so their behavioural tests ran against
  the alert fallback and passed. Every automated check was green while the
  pages rendered none of the components they named.

  Now only a `LoaderError` — the file genuinely is not there — falls back to the
  alert. A `SyntaxError` (exists, does not compile) and any throw from the
  render itself propagate to `Renderer::render()`, which turns them into HTTP
  500 with the real message. The `render()` call moved outside the `try` as
  well: a `LoaderError` raised by a nested `{% include %}` is a failure of the
  template being rendered, not evidence that that template is missing, and must
  not be relabelled as one.

  A missing `{% include %}` target or `{% extends %}` parent is resolved at
  render time, so it used to be caught here too and reported as *the including
  template* being missing — pointing the author at a file that is right there
  while the genuinely absent one went unnamed. That is why `render()` moved out
  of the `try`, not merely why the catch narrowed.

  **Behaviour change — read before upgrading.** This is a bug fix, but it is
  not a silent one, and the blast radius is wider than the styleguide:

  - A page fixture containing a broken component now returns **500 for the
    whole render**, instead of 200 with one alert box among healthy siblings.
  - `component_*()` / `page_*()` are project Twig helpers. Wherever a consumer
    calls them **outside** the styleguide sandbox — a real page template in
    production — a component that was quietly rendering an alert box will now
    raise instead.

  The upgrade therefore turns any *already broken, not yet noticed* component
  into a visible failure. Since not noticing is precisely the bug being fixed,
  assume such components exist rather than assuming they do not: run
  `vendor/bin/styleguide lint --templates=<path>` and one render pass over the
  catalogue before rolling this out, not after.

  The message shown is now the actual Twig error rather than "not found", and
  both new failure paths `error_log()` before rethrowing — a consumer whose CMS
  or proxy swallows the 500 body would otherwise have no server-side trace at
  all, which would be strictly less diagnosable than the behaviour this
  replaces.

  **If a consumer genuinely wants the old resilient behaviour**, the escape
  hatch already exists and is unchanged: register your own `component_*` /
  `page_*` function on the Twig environment before handing it to the package.
  `registerBundledHelpers()` never overwrites a name the project already
  registered, so your implementation wins. No new configuration flag is
  introduced for this — a switch that restores "broken renders as 200" would
  reintroduce the failure mode by name.

## [1.7.2] - 2026-07-28
### Fixed

- **A field with no `label` is named by its key instead of being dropped, when
  its role says no editor fills it.** definition-kit 0.6 made `label` required
  only of a field that projects into `acf.json` — a `role: parent`, `query`,
  `global`, `inherited` or `derived` prop has no editor to write copy for, and
  inventing one was the noise that change removed.

  `FieldsNormalizer` still required it, so every such prop was skipped with a
  warning and vanished from the props table. On eprukaz2025 that was **115
  fields across 32 components**, all of them correctly declared — the
  documentation got worse the moment the theme documented itself properly.

  The props table is developer-facing, so the key is a perfectly good name for
  one. The role vocabulary is closed — `query`, `global`, `parent`, `inherited`,
  `derived` — so a typo, a role removed upstream (`computed`), an empty string
  or a non-string leaves the entry malformed and skipped exactly as before. A
  field that projects — no `role`, or `role: field` — still needs its editor
  label and is still reported without one.

## [1.7.1] - 2026-07-22

### Added

- **`is-styleguide-render` on `<html>` for every component and page render.** A
  component's JS sometimes has to know it is being previewed rather than served
  live — to skip page-load choreography a screenshot would otherwise catch
  mid-flight, or to lift a production-only guard. The renderer is the only layer
  that knows this for a fact, so consumers should not have to derive it.
  Without the class the reachable signal is `location.pathname`, and two real
  components in a downstream project ended up testing
  `startsWith('/styleguide/render/')` — which couples them to this package's
  ROUTING and would break silently the day a route moves, with no failing test
  to say so.

  Emitted unconditionally, with no `iframe` config required, and it composes
  with `iframe.html_class` / the `dark` theme class rather than replacing them.
  Consumers on an older version can seed the same class through
  `iframe.html_class`, so the check reads identically either way and needs no
  version branch.

  Two worked cases from the project that prompted this: a hero whose reveal is a
  1000 ms `setTimeout` plus a 0.5 s transition (the suite shoots ~1.5 s earlier
  and captured a blank frame), and `vanilla-cookieconsent`, whose default
  `hideFromBots` matches `navigator.webdriver` and therefore hides from every
  automated browser — correct in production, a blank baseline in a preview.

  The 404 render is deliberately untouched: it is the package's own error page,
  not a consumer's component, and nothing of theirs runs inside it.

## [1.7.0] - 2026-07-22

### Added

- **`kind:` YAML metadata key on the component/page front-comment.** New closed
  enum (`block | section | element | part | utility`) declaring what a
  component *is* — authorial intent, never derived — surfaced on
  `/api/components` and `/api/pages` alongside `render`. `ComponentParser`
  gains `KIND_VALUES` and `normaliseKind()`, mirroring `RENDER_MODES` /
  `normaliseRender()`, except an absent or unrecognised value normalises to
  `''` rather than a guessed default — see
  `docs/adr/0012-component-kind-taxonomy.md` in `tailwind-base` for the
  taxonomy rationale. `normaliseMetadata()`'s previously-fixed whitelist array
  now includes `kind`.
- **`unknown-kind` lint rule** (Error). `normaliseKind()` swallows an
  unrecognised value into `''` with no other signal, so `vendor/bin/styleguide
  lint` now reports it — parity with the `unknown-render` rule that exists for
  exactly the same reason. Without it a typo like `kind: sectoin` reaches
  `/api/components` silently for any consumer not also running
  `parisek/definition-kit`, which is optional.

## [1.6.2] - 2026-07-21

### Fixed

- **Manifest icons audited as `missing` on WordPress / Drupal consumers.** A
  `site.webmanifest` is fetched and parsed by the *browser*, so its icon `src`
  values must be real URLs — under a theme that means
  `/wp-content/themes/<theme>/static/images/touch/icon-192.png`. `FaviconAudit`
  joined those onto `static_path` anyway, looking for
  `<static_path>/wp-content/themes/<theme>/static/images/…` — a path that exists
  nowhere — so every manifest icon reported `missing` with the file sitting right
  there on disk (and `maskable_icon` never resolved). Consumer paths are now
  stripped back to static-root-relative before any disk read via the new
  `PathGuard::stripAssetBase()`, the inverse of `Renderer::resolveAssetUrl()`.
  Same treatment for the `favicon:` / `og_image:` yaml keys, so a project that
  worked around the sibling `<img src>` bug by hardcoding the full theme path
  stops reporting false `missing` rows too. The echoed `path` stays exactly as
  authored, and browser-facing values keep the URL the manifest actually serves.
  `FaviconAudit::run()` / `OgImageAudit::run()` take the asset base as a new
  optional trailing argument (default `''` — standalone behaviour unchanged).

## [1.6.1] - 2026-07-21

### Fixed

- **Foundations favicon / OG-image previews 404'd on WordPress and Drupal consumers.**
  `FaviconAudit` / `OgImageAudit` echo the docroot-agnostic `styleguide.yaml` path
  (`/images/touch/favicon.svg`) back out, and `foundations.twig` rendered it straight
  into the browser-tab / iOS / share-card mockup `<img src>`s — so on any consumer
  whose static dir isn't the docroot (WordPress: `/wp-content/themes/<theme>/static`)
  every mockup showed a broken image. The audits' browser-facing values are now rebased
  onto `twig_context.templateUrl` via `Renderer::resolveAssetUrl()`, the same treatment
  `iframe.css` / `project.favicon` / `styleguide.logo[*].src` already get.
  `favicon_audit.entries[*].path` and `og_image_audit.path` are deliberately left raw —
  the audit table prints them as a `<code>` echo of what the author wrote. The rebased
  OG-image value lands in a new `og_image_audit.url` twin (additive; `path` unchanged).
  Standalone consumers (empty `templateUrl`) render byte-for-byte as before.

## [1.6.0] - 2026-07-16

### Added

- **Fields overview + canonical fields API (#95, ADR-0002).** Both field-definition doctrines
  (legacy twig-annotation `title`, definition-kit sibling `<id>.yaml` `label`) normalise
  server-side into one canonical, ordered fields list; every other authored key (`mcp`, `wp:`,
  `visible_when`, constraints, …) passes through the API verbatim — open contract, see
  `docs/API.md` § Fields. New sidebar entry **Fields** (`/fields`, shown when any component
  declares fields via `catalog.hasFields`): global searchable overview — filterable by field
  key/label/type or component name — with click-through to the component
  (`/component/<id>?fields=1` opens the drawer). `FieldsDrawer`/`FieldsTable` render labels from
  both doctrines and expand per-row verbatim detail. Malformed field entries are skipped rather
  than failing the whole component, surfacing instead as a warning via `GET /styleguide/api/health`.

### Changed

- **`/api/components` + `/api/fields`: `fields` is now the canonical list** (was: raw YAML map
  pass-through), same on `/api/pages`/`/api/docs` — the same `Field[]` shape
  (`{ key, label, type, description, required, children, ...verbatim }`) via the new
  `FieldsNormalizer` (ADR-0002). Consumers reading the raw map shape must switch to the
  documented `Field` type; unknown authored keys still pass through verbatim. See `docs/API.md`
  § Fields canonicalisation.

## [1.5.1] - 2026-07-16

### Fixed

- **Browser-tab favicon regression since the Vue rewrite.** `<link rel="icon" id="sg-favicon-tag">`
  shipped with an empty `href` on every SPA page: the server-side tag patch was removed when
  `dispatchSpa()` switched to the single `#sg-config` injection, but no SPA code ever consumed
  `config.favicon` for the link (only the sidebar `<img>` had a consumer, which is why it went
  unnoticed). Document-level config consumption (favicon link, `data-default-locale`, title seed)
  is now consolidated in `frontend/src/lib/documentChrome.js`, an unconfigured favicon falls back
  to the generic glyph, and a Playwright assert guards the producer→consumer wiring end to end.

## [1.5.0] - 2026-07-15

### Added

- **Prefer a sibling `<id>.yaml` component definition over the twig annotation (#91).**
  Transitional support for tailwind-base's incoming per-component canonical definition file
  (`<id>.yaml`, sibling of `<id>.twig`). `ComponentParser` now checks for it first via a new
  `readComponentMetadata()` helper shared by `parse()` and `parseAll()`; a malformed or missing
  `<id>.yaml` falls back to the existing `{# … #}` twig-comment parsing, unchanged. Purely
  opt-in and fallback-safe: a project with no `<id>.yaml` files renders exactly as before.

### Changed

- **HealthWarningBadge opens a native `<dialog>` (#89).** Clicking the parser-warnings badge
  now lists every warning (file + message) in a modal — the previous console.warn-only click
  read as a dead button. Esc/backdrop/close-button dismissal comes from the native element;
  `console.warn` stays as a debugging side channel. New `health.dialog_title`/`dialog_close`
  i18n keys (cs/en); `health.warnings_title` no longer mentions the console.

### Fixed

- **Sidebar respects authored `weight:` order (#92).** `buildTree` (prefix grouping) re-sorted
  every section alphabetically client-side, silently discarding the server's weight-sorted
  order — a `weight: 1` homepage rendered after "404". Nodes now keep the incoming API order
  (weight, cs-collation name tiebreak); groups sit where their first member appears and group
  children keep authored order too. Default-weight sections look unchanged — the server
  tiebreak already produced the alphabetical order.

## [1.4.0] - 2026-07-15

### Added

- **Standalone icon catalog page (#87).** New optional `icons:` yaml block (groups of
  `ico-*.svg` entries — generated by the consumer's sync tooling, see
  portadesign/tailwind-base#272) gets its own first-level DOKUMENTACE page at
  `/styleguide/icons` (render endpoint `/styleguide/render/icons/index`): inline SVG tiles
  grouped per category, icon name + optional human label per tile. Markup is prepared
  server-side by the new `IconsCatalog` — the consumer-side `{{ attribute }}` Twig
  placeholder is stripped, legacy fixed `width`/`height` roots are normalized to a
  synthesized `viewBox`, script vectors (`<script>`, `<foreignObject>`, `on*` handlers,
  `javascript:`/`data:` hrefs) are removed, and every file read goes through the shared
  `PathGuard` containment. `multi`-color icons (brand marks with own fills) are badged
  instead of tinted; missing/unreadable files render a loud dashed missing-state tile.
  The sidebar entry is gated on the new sg-config `hasIcons` flag, so a project without
  an `icons:` block gets no dead menu item and renders unchanged.

## [1.3.0] - 2026-07-12

### Added

- **Flexible color model (#71).** `colors:` palettes accept a free `swatches:` list
  (named colors, optional per-swatch `css_variable`) alongside the existing Tailwind-style
  `shades:` map — projects without a 50–950 scale finally render a sane overview. Both
  shapes normalize through the new `ColorPalettes`/`ColorUtil` layer; swatch text color
  (light/dark) is now computed from the hex via WCAG relative luminance instead of the
  hardcoded shade-name list, so dark 100s and light 700s stop guessing wrong. Foundations
  markup adapts to small palettes (capped swatch tiles, wrapping strip, truncating labels).
  All swatch data is `html_attr`-escaped into the Alpine attributes in `foundations.twig`
  (autoescape is off in this package), so free-form swatch names carrying apostrophes or
  quotes render safely. OKLCH values are computed from the hex when the yaml omits them and
  are the preferred lightness basis.

- **Contrast / a11y layer (#72).** Every swatch on the overview now grades white/black
  text against WCAG AA (4.5:1) — dot badges on the tile, exact ratios in the tooltip and
  hero — and an expandable matrix grades every color × color pair (all palettes + white +
  black) with AAA / AA / AA-large / fail verdicts. Computed server-side from the hex via
  the #71 normalization layer; zero yaml changes needed (new `labels.contrast_matrix*`
  keys are optional with English defaults).

- **Favicon audit section (#73).** Foundations gains a `#favicon` section: the favicon
  rendered in simulated contexts (browser tab light/dark, iOS home-screen icon, Android/PWA
  maskable icon) plus a server-side audit checklist — file existence, real pixel dimensions
  vs. expectations (`png_96` 96×96, `apple_touch` 180×180), parsed ICO contents, manifest
  JSON validity with per-icon existence checks, and the `theme_color` swatch. Audited by the
  new `FaviconAudit` class, which runs entirely server-side against `static_path`; every
  configured path (and every manifest icon `src`) is containment-checked to stay under
  `static_path` before any filesystem read. Checklist labels are overridable via optional
  `labels.favicon*` keys, all with English defaults — no yaml changes are required beyond
  the existing `favicon:` block.

- **OG image audit section (#74).** Foundations gains an `#og-image` section: the optional
  `og_image:` yaml key renders as share-card mockups — Facebook/LinkedIn (1.91:1 crop),
  X/Twitter summary_large_image (2:1 crop), and a Slack unfurl — plus a compact server-side
  audit checklist covering existence, real pixel dimensions vs. the ≥ 1200×630 recommendation,
  aspect ratio vs. the 1.91:1 convention, and file size against platform limits (warn > 1 MB,
  error > 8 MB). Audited by the new `OgImageAudit` class, which shares the containment-hardened
  `PathGuard` helper with `FaviconAudit` (#73) rather than duplicating its scheme-URI rejection
  and realpath-under-`static_path` checks. The section always renders — an empty-state prompt
  covers the unconfigured case, since an OG image is expected on every project. Checklist
  labels are overridable via optional `labels.og_*` keys, all with English defaults.

### Changed

- **Foundations interactivity no longer requires the consumer to ship Alpine (#79).**
  `templates/foundations.twig` drops all Alpine directives; swatch switching, copy-to-clipboard
  and the contrast-matrix toggle now live in a package-shipped, dependency-free
  `dist/foundations.[hash].js`, injected for foundations renders exactly like the existing
  foundations CSS bundle. The hero server-renders the default swatch, so the no-JS view shows
  real data. Consumer component demos inside the iframe are unaffected — they keep using
  whatever the consumer bundles.

- **`|resizer` now emits tuple-declared variants for real fixture images too, not only
  `placeholder()` fakes** ([#70](https://github.com/parisek/styleguide/issues/70)). Every tuple
  becomes an entry reusing the ORIGINAL `src` (no image pipeline — the browser downloads one
  file) with the tuple's declared `width`/`height`/`media`, so the styleguide `<picture>` DOM
  mirrors the multi-source markup the CMS resizer emits in production — what DOM-structural
  checks (tailwind-base's `picture.contract.js` sharpness contract) assert against. With
  real-content fixtures (the `picture.md` "prefer real content" default) previously passing
  through untouched, the contract silently skipped exactly the fixtures projects prefer.
  Missing tuple axes derive from the fixture's `width`/`height` metadata; without metadata the
  provided axis is kept and the other omitted (never invented). `.gif` fixtures pass through
  whole — parity with timber-kit `Resizer::$skip_animated` (animation can't be cheaply proven
  from a URL, and flattening an animated preview is the dangerous direction). Verified against
  a real consumer (pm-a): 220 visual baselines unchanged, behavior picture-contract coverage
  grew from 16 to 26 renders with no failures.

- **Malformed metadata YAML now surfaces in `GET /styleguide/api/health` instead of silently
  dropping the component from the catalogue.** `ComponentParser::parseTwigComment()` throws
  `ParseException` on invalid YAML (previously degraded to `false`); the existing resilience
  paths in `parse()`/`parseAll()` catch it and record a `getWarnings()` entry, so the walk
  continues and the broken file is named. Variant sibling annotations keep the old
  fall-back-silently behaviour (caught at the `discoverVariants()` call-site). Real-world
  trigger: an unquoted `{ padding-top: 0 }` in a field description made two sloneek
  components vanish with no trace. Behavioural note for direct `parseTwigComment()`
  consumers: wrap in `try/catch (ParseException)` if you relied on the `false` return.
- **`styleguide lint` reports `metadata-yaml-invalid` (Error) for malformed metadata YAML** instead
  of crashing on the propagated `ParseException` — distinct from `unindexed` (no metadata comment
  at all), because the author DID write metadata and the component is guaranteed missing from the
  catalogue.

## [1.2.0] - 2026-07-09

### Added

- **`styleguide.data.yaml` / `styleguide.data-<name>.yaml` sidecars + `styleguide_data()` Twig function.** A component/page/doc directory may now ship one or more pure-YAML sidecars — `styleguide.data.yaml` (the DEFAULT set, no-arg `styleguide_data()`) and any number of `styleguide.data-<name>.yaml` NAMED sets (`styleguide_data('<name>')`), `<name>` matching the SAME `[a-z0-9-]+` id rule already used for `styleguide.<variant>.twig` variant ids — a flat naming family living directly in the component directory, mirroring the variant-sibling convention rather than introducing a second nested `data/` concept. `'default'` is a RESERVED set name — `styleguide_data('default')` throws an `\InvalidArgumentException` before touching the filesystem, pointing at the no-arg call instead, so a stray `styleguide.data-default.yaml` can never be loaded through either door. Solves a real gap: Twig's `{% include %}` can't export variables back to the caller, so several `styleguide.<variant>.twig` siblings sharing bulky demo data had no clean way to share it short of duplicating the data or an `{% extends %}`-based "data template" trick (still valid as an escape hatch for expression-heavy demos that can't be plain YAML). Resolution is always scoped to the CURRENTLY rendering component's own directory — there is no cross-component lookup — and its "currently rendering" context is cleared (reset to `null`) immediately after each render completes, so a `styleguide_data()` call reaching the environment between renders throws instead of silently reusing a stale directory. Any `{ placeholder: {...} }` node anywhere in the tree — at any depth — is recursively resolved into the exact shape `placeholder()` itself returns, with `ratio:` (colon-separated, e.g. `"16:9"`) accepted as a YAML-only alias for `Placeholder::generate()`'s own `aspect:` option (slash-separated; the alias converts the separator too, and an explicit `aspect:` always wins over `ratio:` when both are present); `src:`/`url:` string values are recursively rebased onto `templateUrl`/`homeUrl` (same rules as `resolveAssetUrl()` — including root-relative paths like `/dist/foo.png`, which ARE rebased, not treated as absolute). An invalid `<name>` (doesn't match `[a-z0-9-]+`, which also rejects traversal-shaped values like `'../x'`, `'a/b'`, `'%2e%2e'`) is rejected before the filesystem is touched; a missing set → `RuntimeException` naming the expected path (relative to `templates_path` — the absolute path is logged via `error_log()` instead, never leaked into rendered 500-page markup) AND enumerating every data set actually present in that directory (a typo aid); an empty/`null`/`{}`/`[]` sidecar resolves to `[]`, while a bare-scalar top-level node throws a `RuntimeException` naming the actual shape found; malformed YAML → Symfony's `ParseException` propagates unchanged (same uncaught contract as `styleguide.yaml` itself), and since no object/custom-tag parse flags are ever passed, a `!php/object`-tagged node resolves to `null` (never a real PHP object) and an arbitrary custom tag hits the same `ParseException`. Never collides with variant-sibling discovery (`.yaml` vs. the `.twig`-only glob). Discovered while wiring `mairateam`'s shared hero demo data. See `README.md` § *YAML sidecar data* and `docs/API.md` § `styleguide_data()`.

## [1.1.2] - 2026-07-08

### Fixed

- **Doc entries are never responsive.** A doc page is prose — like `foundations`/`overview` — never a widget meant to be previewed at different breakpoints, but its `responsive` YAML key still defaulted to `true` like a component/page, so a doc got the viewport-preset/width toolbar unless every author remembered to set `responsive: false` by hand. `ComponentParser` now forces `responsive: false` for every `doc` entry regardless of the YAML key — even an explicit `responsive: true` in a doc's front-comment has no effect. Component/page kinds are unaffected (still default `true`, opt out with `responsive: false`).
- **Consumer `iframe.body_class` no longer bleeds onto doc pages.** Same bug shape as the foundations fix in [1.1.0]: `render-cell.twig` applied the consumer's site-wide `iframe.body_class` to `<body>` for `doc` renders too — a consumer with a dark `iframe.body_class` broke prose readability on a real doc page, reported after a consumer's doc rendered with the site's dark brand background. The global class is now skipped for `kind == 'doc'`, mirroring `foundations`. Deliberate difference from `foundations`: the **per-entry** `body_class` (authored in the doc's own YAML front-comment) still applies — it's an explicit per-doc opt-in by the author, not a site-wide bleed, so it remains the doc's escape hatch.

## [1.1.1] - 2026-07-08

### Fixed

- **Sidebar favicon gets protective padding.** The project favicon in the sidebar header rendered edge-to-edge inside its rounded box — icons without their own safe-area looked glued to the corners. The image now sits inset (`p-1`, `object-contain`) so any favicon shape breathes.
- **Sidebar-toggle icon stays a hamburger.** The open-state morph into an X read as "close/dismiss" rather than "menu" and was misleading next to the sidebar's own close affordances; the icon is now static in both states (`aria-expanded` still carries the state for assistive tech).

## [1.1.0] - 2026-07-08

### Added

- **Components may ship ONLY named variant fixtures — no bare `styleguide.twig` required.** A component/page/doc directory with `styleguide.<id>.twig` siblings and no bare `styleguide.twig` now still surfaces as a renderable entry: `has_styleguide` goes `true` from named variants alone, not just from the bare sibling or the legacy `styleguide:` flag, so an all-named component is no longer silently filtered out of the sidebar/palette/overview. New additive `has_default_variant` field on `/api/components`/`/api/pages`/`/api/docs` (`true` only when `<id>/styleguide.twig` itself exists) lets the SPA's variant grid tell "has some fixture" apart from "has the unnamed default fixture" — `VariantGrid.vue` now shows its synthetic "Default" tile only when `has_default_variant` isn't explicitly `false`, so a variants-only component's grid shows exactly its named tiles (all click-to-isolate, the first included) with no broken/empty tile pointing at the component's raw production template. See `docs/API.md` § `/api/components` and `README.md` § *File-convention variants → All named, no bare default*.

### Fixed

- **Consumer `iframe.body_class` no longer bleeds onto the foundations page.** `render-cell.twig` applied the consumer's site-wide `iframe.body_class` (and the per-entry `component.body_class`) to `<body>` for every kind, including `foundations` — a package-owned page with a fixed zinc-on-white palette. A consumer with a dark `iframe.body_class` (e.g. a dark brand background) made the foundations page's headings/cards nearly invisible, discovered in the `mairateam` project after the 1.0 bump. Both classes are now skipped for `kind == 'foundations'`; component/page kinds are unaffected. The existing light/dark `body { background-color }` safety net in `<head>` is untouched.


## [1.0.0] - 2026-07-07

### Added

- **`styleguide lint` CLI subcommand.** Reports metadata quality issues across `templates/`: unindexed templates (no parseable `name:`), dead `styleguide:` YAML content, broken `usage:` cross-references, unknown `render:` values, and empty `description` strings. `--type=component|page|doc` (default: all three), `--format=text|json` (default: text), reuses `--templates`/`--pretty`. Exit `0` clean, `1` warning/error findings present, `2` usage/internal error — a three-tier contract specific to `lint` (`list`/`show` keep their existing `0`/`1` codes). See `docs/API.md` § CLI and `README.md` § Command-line catalogue. The `broken-usage-ref` check and the catalogue itself now share one `ComponentParser::normaliseUsage()` helper, so a `usage:` value — comma-separated string as authored, or an already-array YAML value — is parsed into ids exactly once; `/api/components`/`/api/pages`/`/api/docs` emit the result as `usage: string[]` rather than the raw CSV.
- **New `GET /styleguide/api/health` endpoint.** Reports per-file parse warnings (`ComponentParser` now catches `\Throwable`, not just YAML `ParseException`, so one pathological template no longer 500s the whole `/api/components` catalogue — it's skipped and recorded instead) plus component/page/doc counts. A separate endpoint rather than a `_warnings` field on the existing four, which each emit a bare JSON array with no additive slot for a sibling field.
- **`?theme=light|dark` on the render endpoint.** Implements the contract `README.md`/`docs/API.md` already documented but the code never enforced (doc drift closed). Whitelisted server-side (`Router::whitelistTheme()`) — anything other than the literal string `dark` resolves to `light`. Stamps `class="dark"` + a matching `color-scheme` on the rendered `<html>`; inert for projects without dark-mode CSS. SPA toolbar gained an iframe-theme toggle independent of the chrome theme.
- **Optional `auth` config key.** `callable(array $route): bool` checked once per request before any dispatch; return `false` to respond `403 Forbidden` (plain text) before SPA/render/API/asset handling runs. `null` (the default) preserves today's behaviour — no gating. A non-`null`, non-callable value throws `InvalidArgumentException` at construction (fail loudly at boot instead of silently allowing every request), and an `auth` callable that throws is treated as a denial and logged via `error_log()` rather than letting the exception reach the response (fail closed). Documented alongside a recommendation to prefer web-server-level HTTP Basic Auth for publicly reachable deployments.
- **Auto-discovered `styleguide.<variant>.twig` sibling files.** `ComponentParser` now globs a component/page/doc directory for `styleguide.<id>.twig` files (`<id>` matching `[a-z0-9-]+`) and surfaces them as an additive `variants: [{id, title, description}]` field ([] when none exist — every pre-existing template keeps this BC default). The filesystem is canonical: an id with no matching file is silently dropped rather than fabricating a phantom variant. Display metadata (`title`/`description`) is authored directly in the sibling file's own first `{# … #}` comment — the same front-comment convention every component/page template already uses — with the component's YAML `variants:` map (`<id>: <title-string \| {title?, label?, description?}>`, `label:` a legacy alias for `title:`) kept only as a fallback for templates written before per-sibling annotations existed; a missing or malformed sibling annotation falls through to the map, then to the id, without ever failing the whole component. Ordered by id (== filename order). Passed through verbatim by `/api/components`, `/api/pages`, `/api/docs`, and the `list`/`show` CLI commands, alongside the object's own sibling-detection flag, now named `has_styleguide` for casing consistency with `body_class` and the rest of the object. See `docs/API.md` § Component YAML metadata and § Component Twig file conventions.
- **`?variant=<id>` on the render endpoint** resolves the auto-discovered `styleguide.<id>.twig` sibling in place of the default `styleguide.twig`, for `component`/`page`/`doc` kinds. Whitelisted server-side against `^[a-z0-9-]+$` (`Router::whitelistVariant()`) on both the render endpoint and the SPA-shell deep links (`/component/<slug>`, `/page/<slug>`, `/doc/<slug>`) so `Router::synthesizeEmbeddedRoute()` can forward it across the iframe-embed swap. Absent, invalid, or unknown-but-well-formed values fall back silently to the default `styleguide.twig` → `<slug>.twig` chain — never a 404 — so a bookmarked deep link survives a deleted/renamed variant file. Query-only, no cookie fallback (unlike `theme`): a variant is scoped to one deep link, not a visitor preference worth persisting, so an in-iframe native navigation to a link without its own `?variant=` loses it on the swap — an accepted, documented gap. Composes independently with `?theme=`. `?variant=<id>` is deep-linkable via the SPA's own `?variant=` query param, silently reset on navigation to a different entry unless the incoming URL itself carries a valid one for that entry — see the variant grid bullet below for how the SPA surfaces this today.

- **Variant grid — every variant as its own preview screen, tiled to fit the canvas (SPA-only; prototype).** The toolbar pill switcher is gone, and so is the short-lived server-side stacked view: the render endpoint's `?variant=` semantics are unchanged from the file-convention variants feature above (no `?variant=` → the default `styleguide.twig` body only, single block, no headings; `?variant=<id>` → isolate that one block). Instead, whenever the SPA's current entry has discovered variants and no `?variant=` is selected, the preview area becomes a responsive grid of independent `<iframe>` tiles — the default fixture first, then each discovered variant in order. Each tile gets a slim header (the variant's title, plus its `description` when supplied). A deep-linked `?variant=<id>` still shows the classic single preview of just that variant (an unknown/removed id falls back to the grid, not a 404 and not a stale "selected" pill — there is no pill any more).
  - **Device presets now apply per tile, with one shared scale readout in the toolbar.** The toolbar's responsive-width preset dropdown (+ custom width + orientation toggle), previously hidden while the grid was active, now stays visible and functional: a fixed-width/fixed-height preset (Mobile, Tablet, …) renders every tile's iframe at exactly that preset's logical size, then scales the whole tile down (never up) to fit that tile's own measured cell width. Since the shared preset and (uniform cell widths) the resulting zoom are identical across every tile, the scale no longer repeats in each tile's header — the toolbar's viewport trigger label now shows it once instead (e.g. `Mobile 375 × 667 (84 %)`, the same `(NN %)` convention the classic single preview already used), and only when the shared zoom is below 100%. Full stays fluid (100% cell width, auto content height, no scaling) — the grid's original behavior. Drag-to-resize handles remain single-preview-only (the grid has none to hide).
  - **Tile density — Auto | 1 | 2 | 3 | 4.** A new toolbar dropdown (grid mode only, matching the device-preset trigger's own rounded-pill/icon/label/chevron shape) replaces the earlier rows/grid layout toggle with five density options — inspired by Histoire's single/grid story layout, extended to be preset-aware. "Auto" (the default) derives the `auto-fit` `minmax()` column basis from the shared viewport preset's effective width instead of one fixed constant for every preset — a Desktop preset (1280 px) settles on far fewer tiles per row than Mobile (375 px) on the same canvas; Full keeps the original fixed 420px basis. "1"–"4" fix the column count exactly (`repeat(N, minmax(0, 1fr))`), ignoring the preset — "1" is the direct visual replacement for the old "rows" stacked layout (a single-column grid with the same subgrid header-height sharing renders identically). Persisted under `sg-variant-columns` in localStorage; a pre-existing `sg-variant-layout` value migrates once (`"rows"` → `1`, `"grid"` → `"auto"`) and the legacy key is removed. Tiles no longer stretch to the tallest one in their row, and the pre-load placeholder height dropped from a visibly over-tall 320px to a much smaller 96px.
  - **Click-to-isolate, with a subtle expand-icon hint.** A variant tile's header is now a click/keyboard affordance that navigates straight to `?variant=<id>` (the classic single, resizable preview) — no more re-selecting it from a dropdown. A small expand icon at the right edge of every clickable header (muted, revealed on hover and on keyboard focus) makes the click-through discoverable; the Default tile's header carries neither the affordance nor the icon — there is no route that shows it alone in the classic single preview without also satisfying the grid's own activation rule (any entry with variants and no `?variant=` selected always lands back on the grid).
  - **Breadcrumb-based return to the grid, replacing the earlier "← All" toolbar back control.** Once a variant is isolated, the toolbar breadcrumb gains a trailing Variant segment ("Section / Component name (slug) / Variant title") and its component-name crumb itself becomes a click/keyboard link back to the grid — standard breadcrumb semantics instead of a dedicated button. The crumb stays a plain, non-interactive label whenever no variant is isolated (nothing to go back to). The description bar (between the toolbar and the usage panel) also picks up variant context: while isolated, it shows the variant's own `description` (prefixed with its title, styled like the grid's own tile-header titles) in place of the component/page's general description — replaced, not appended, since the variant's own description is the more specific of the two; a variant with no description of its own leaves the bar showing nothing rather than falling back to the general blurb.

### Changed

- **Sidebar prefix-tree groups drop the chevron.** The component-section and Pages-section group rows (e.g. "Widget — 4") no longer render a rotating arrow glyph before the label — the count badge alone signals a group, and the label now sits flush at the same left padding as every flat sibling item instead of being indented out of line. The whole row is still the expand/collapse toggle; `aria-expanded` keeps the state programmatically discoverable now that the visual chevron cue is gone.
- **Light motion layer added across the SPA chrome**, all gated behind `@media (prefers-reduced-motion: no-preference)` (Tailwind's `motion-safe:` variant, or a dedicated CSS keyframe for anything Tailwind can't express) so a reduced-motion preference gets an instant state change instead of a tween: the toolbar's hamburger button morphs its three bars into an X (~200ms) when the sidebar toggles; the mobile sidebar slide-over now uses a 240ms `cubic-bezier(0.32,0.72,0,1)` easing plus a backdrop opacity fade (~200ms) instead of a hard show/hide; sidebar sections and prefix-groups expand/collapse via a CSS `grid-template-rows` 0fr↔1fr tween instead of snapping open/closed; the variant grid's tiles get a staggered entrance (opacity/translateY, ~180ms, 30ms stagger per tile) on first render; the command palette fades and scales in (~120ms) on open.
- **Preview navigation no longer flashes the previous entry's content.** The preview `<iframe>` is now keyed by its own src identity, so navigating to a different component/page/doc (or reloading, or toggling the iframe theme, or switching a variant) unmounts the old iframe and mounts a genuinely fresh one instead of just repointing one persistent element's `src` — a real browser used to keep painting the old document until the new one finished loading. The pane's measured content height also resets immediately on navigation instead of holding the previous entry's height until the new document reports its own, which used to make the preview pane visibly jump. The variant grid applies the same fix per tile.
- **⌘K/Ctrl+K now opens a command palette instead of focusing the sidebar's filter input.** The palette (`SearchPalette.vue`) ranks components/pages/docs by a new weighted multi-field score (`lib/searchMatch.js`'s `scoreEntry()` — name > id > category > description, exact > prefix > substring), groups results by section, and is fully keyboard-navigable (arrows with wraparound, Enter to open, Esc to close; a second ⌘K/Ctrl+K also closes it). The sidebar's own inline filter input is unchanged and still works as before. One behavior narrowed as a side effect: Escape-to-clear-the-filter used to be global (any focus state); it's now scoped to firing only while that filter input itself has focus, so it no longer fights with the palette's own Escape-to-close.
- **SPA chrome rewritten from Alpine.js 3 to Vue 3 + Pinia + vue-router** (Phase 1 of the Styleguide 2.0 roadmap). 1:1 feature parity — no new user-facing behavior. The `dist/` bundle is `@internal` and not covered by SemVer, but for transparency: every viewport preset/zoom/rotation, the sidebar prefix-tree grouping, search, locale switching, theme cycling, the fields drawer, and the usage/link cross-reference panels now ship with unit tests (Vitest) and a headless-browser parity suite (Playwright, running in CI for the first time — the previous Alpine-era browser suite was local-only).
- `Styleguide::dispatchSpa()` now injects a single `<script id="sg-config" type="application/json">` payload into `dist/index.html` instead of 6 separate regex substitutions, and throws when that injection point is missing instead of silently shipping a half-patched shell.
- New CI job asserts committed `dist/` is byte-for-byte reproducible from `frontend/` source (`npm run build && git diff --exit-code dist/`).
- **Helper registration no longer matches Twig exception text.** `tryAddFunction()`/`tryAddFilter()` used to rethrow unless the `LogicException` message contained the literal substring `"already registered"` — version-fragile and untested. They now always swallow (never crash a consumer's boot over a Twig-internal message change) and log to `error_log()` when the message doesn't match the expected collision, so the rare genuine-misuse case still leaves a trace.

### Fixed

- **Iframe dark theme no longer resets on in-iframe navigation.** A native link click inside dark-toggled render content (e.g. a nav link to another `/styleguide/page/...`) re-issues a `Sec-Fetch-Dest: iframe` request carrying no `?theme=` of its own, so `Router::synthesizeEmbeddedRoute()` used to hardcode `light`, silently reverting the visitor's choice. The SPA toolbar's iframe-theme toggle now also writes an `sg-iframe-theme=dark|light` cookie (`path=/styleguide`, `SameSite=Lax`); the router reads it as a fallback — through the same whitelist as the query param — whenever the request's own `?theme=` is absent. An explicit `?theme=` still wins over the cookie.
- **`#sg-config` JSON injection hardened against script-breakout XSS.** `dispatchSpa()` now encodes with `JSON_HEX_TAG` in addition to its existing flags, so a consumer-controlled value containing a literal `</script>` can no longer terminate the `#sg-config` element early.
- **Render-time exceptions now return HTTP 500.** A component/page/doc template that throws during render used to respond `200 OK` with the error markup embedded in the body — a health check or CI canary hitting `/render/<kind>/<slug>` couldn't distinguish a broken component from a working one. `Renderer` now calls `http_response_code(500)` before returning the (still-visible) error markup. `render404()` is unaffected.
- **`.map` files now serve as `application/json`.** `AssetServer` fell through to `mime_content_type()` for `.map` extensions (typically `text/plain`); explicit `application/json; charset=utf-8` matches their actual content.
- **Foundations CSS glob picks the newest file when several match.** `resolveFoundationsCssUrl()` used to return whatever `glob()` happened to list first when a stale `dist/foundations.*.css` from a previous build wasn't cleaned up; it now picks the newest by mtime and logs a warning via `error_log()`.
- **Variant grid tiles no longer grid-blow-out to 100% zoom for any fixed-width preset wider than the tile's own cell.** Real browsers (unlike the jsdom-based unit tests, which stub `clientWidth` and never actually lay anything out) default a CSS grid item's automatic minimum size to its content's min-content size — the tile card and its content-area wrapper had neither set `min-width: 0`, so a scaled-down device preset's own fixed-width iframe kept forcing its ancestor tracks to grow back to the iframe's full logical size, measuring that inflated width right back into the next zoom calculation and permanently pinning it at 100%. The "scale down to fit this tile's own measured cell width, never up" behavior documented since the original device-presets feature never actually engaged in a real browser as a result. Both the tile card and its content-area wrapper now carry `min-w-0`.
- **A fixed-width preset's scaled tile screen no longer overflows and gets clipped on its right edge.** `VariantGrid.vue`'s per-tile cell-width measurement read the content-area wrapper's `clientWidth` — its padding-box width, which includes the wrapper's own `p-3` — so `computeTileGeometry()`'s zoom fit against a cellWidth ~24px too generous; the resulting `wrapperWidth` (and the scaled iframe inside it) rendered past the wrapper's true content box and lost its right edge to the wrapper's `overflow: hidden`. `registerCell()` now measures the wrapper's content-box width (its `clientWidth` minus its own padding) instead, matching what its `ResizeObserver` already reported on every subsequent tick — both the initial synchronous read and every resize now agree on the same number, and the scaled screen renders centered with equal left/right gaps and no cropped edge.

### Documentation

- **`docs/API.md` fixes.** The `/api/fields` response shape documented an `{id, type, name, fields}` union that never existed — `FieldsEndpoint::handle()` has always emitted `{component_id, component_name, fields}` (matching `README.md`'s copy, which was already correct). Also documented three bundled Twig filters (`cachebust`, `format_date`, `custom_price_format`) that shipped since 0.1.3/0.3.8 but were never added to the § Twig functions & filters table.
- **CHANGELOG archived.** Entries older than `[0.4.0]` moved to `CHANGELOG-archive.md` (byte-for-byte relocation, nothing edited) to keep the active changelog focused on recent series.
- **Stale e2e Layer B removed.** `tests/e2e/smoke-browser.sh` reached into `window.Alpine.store(...)`, a global the Vue rewrite removed — it had been dead code since Phase 1. Deleted the script and its `run.sh`/CI wiring; the Playwright suite (`tests/e2e/playwright/styleguide.spec.js`) already covers the same behaviour and, unlike its predecessor, runs in CI.
- **`docs/MIGRATION.md` added.** Step-by-step guide for replacing a bespoke, hand-rolled styleguide with this package: the common bootstrap/config/rewrite/lint/cleanup steps once, then per-project deltas for the fleet's `centrumocnichvad` (Tailwind v3 + SCSS, dual CSS bundle), `suys-static` (Drupal-backed Twig, dead `styleguide:` YAML content), and `bootstrap-base` (Bootstrap 5, `picsum.photos` fixture images) migrations. Linked from `README.md` § `lint` — metadata quality report.
- **Sibling `styleguide.twig` is now documented as the official fixture convention** (`README.md` § Fixtures & sample data); the `styleguide:` YAML key stays functional as a presence-only flag for backward compatibility, but content under it is flagged by `lint` (`dead-styleguide-content`).

## [0.6.5] - 2026-06-22

### Fixed

- **Toolbar crowding on narrow viewports.** Below `lg` the preview toolbar's secondary actions (Canvas / open-in-new / reload) now collapse into a single ⋮ overflow menu instead of colliding with the breadcrumb and the viewport dropdown; inline icons stay on `lg+`, and the viewport dropdown remains one-tap at every width. New i18n key `toolbar.more_actions`. (#61)

## [0.6.4] - 2026-06-22

### Fixed

- **Pages section now groups by name prefix.** The prefix-tree grouping (≥3 items sharing a `"<Prefix> - <Suffix>"` name collapse under a `<Prefix>` group) applied only to component sections — the Pages list rendered flat, because the tree builder walked `this.items` (components) and never `this.pages`. Added `components.pagesTree` and gave the Pages section the same search-vs-tree rendering, so e.g. "Hlavička - static / sticky / absolute / fixed" collapse under a "Hlavička" group (prefixes with < 3 members stay flat, same rule as components). (#59)

## [0.6.3] - 2026-06-22

### Fixed

- **Orientation toggle showed the wrong axis for Desktop presets.** The portrait/landscape switch bound its active state to `previewRotated` (relative to the preset's canonical shape); since Desktop presets are landscape-canonical, `rotated=true` renders portrait, so the toggle highlighted "landscape" while the preview was visibly portrait — and the mismatch survived a refresh. The toggle now reads/sets **absolute** orientation (`ui.isPortrait` / `ui.setPortrait()`, derived from the effective display dimensions), correct for both portrait-canonical (Mobile / Tablet) and landscape-canonical (Desktop) presets. (#57)

## [0.6.2] - 2026-06-22

### Fixed

- **Last indigo removed from the chrome.** The Fields-drawer `textarea` field-type badge (a categorical palette) was the only remaining indigo; flipped to red to match the Porta-red accent, so the SPA chrome is fully indigo-free. (#55)

## [0.6.1] - 2026-06-22

### Fixed

- **Tall / rotated preset scaling.** Device presets with a canonical height (including rotated ones — e.g. a rotated Desktop at 800×1280) overflowed the preview pane vertically and tucked their top edge under the toolbar where it couldn't be scrolled into view. Restored **fit-to-bounds** scaling: `zoom = min(1, availW/w, availH/h)` for fixed-height presets, so the whole emulated device — top edge included — stays visible. Full / Custom (no canonical height) remain width-only; scaling only ever shrinks, never upscales. (#53)

## [0.6.0] - 2026-06-22

### Changed

- **SPA chrome redesign — sidebar + toolbar.** Cleaner, birdclaw-influenced visual language with a Porta-red accent. Sidebar: active item is a red pill (across docs / components / pages / prefix-tree children), bullet dots dropped, airier rows, a "SEARCH" label + pill input, and a circular outlined theme toggle (stroke sun/moon/monitor). Toolbar: the desktop segmented viewport bar and the separate mobile menu are unified into **one labelled dropdown at every width** (`<word> · <W×H> ▾`, red active row); the KOMPONENTA badge + page usage chip move from indigo to Porta red. Collapsible sections, count badges, and the automatic prefix-tree are all retained. (#51)

### Added

- **Mobile sidebar overlay.** Below `lg`, the sidebar becomes a fixed slide-over (default-closed) opened by the hamburger over a backdrop; selecting a nav item closes it — so the preview gets full width on phones instead of being squeezed to ~100px. New i18n key `search.label` (cs `Hledat` / en `Search`). (#51)

### Fixed

- **Sidebar favicon fallback.** The SPA sidebar `#sg-favicon` swaps in a generic glyph via `onerror` when the configured favicon 404s, instead of the browser's broken-image icon (companion to the standalone-bar fallback from 0.5.0). (#51)

## [0.5.0] - 2026-06-22

### Added

- **Asset paths resolve against `twig_context.templateUrl`.** Every consumer-supplied asset path the package emits — `iframe.css` / `iframe.js` / `iframe.fonts[]`, `project.favicon` (the `<link rel="icon">`, the standalone-bar `<img>`, and the SPA sidebar `#sg-favicon`), and `styleguide.logo[*].src` (the foundations overview) — is now rebased onto the bootstrap's `templateUrl` at render time via the new `Renderer::resolveAssetUrl()`. This lets `styleguide.yaml` keep one short, docroot-agnostic path (`/dist/css/style.css`) that resolves correctly in **every layout**: standalone (empty `templateUrl` → unchanged), WordPress (`/wp-content/themes/<theme>/static/…`), and Drupal (`/themes/custom/<theme>/static/…`) — no per-CMS hardcoding, no `STYLEGUIDE_ASSET_PREFIX`-style docroot guessing. Backward compatible: an empty base is a no-op (byte-for-byte the old output); already-absolute-under-base paths are left untouched (no double prefix); external (`https://…`, `//cdn…`, `data:`) and anchors (`#…`) are never rebased. Fixes blank / CSS-less page renders (and the slow `/dist/...` 302-redirect loop) when the styleguide is served from a theme rather than from the static dir as docroot. (#46, #49)

### Fixed

- **Standalone-bar favicon fallback.** The "← back to styleguide" bar (shown when a render is opened in its own tab) now swaps a generic glyph in via `onerror` when the configured favicon 404s, instead of painting the browser's broken-image icon next to the page title — mirroring the SPA sidebar's favicon fallback. (#47)

### Documentation

- README gains an **"iframe asset paths — resolved against `templateUrl`"** section: a per-layout resolution table (standalone / WordPress / Drupal) and the `resolveAssetUrl()` rules. (#48)

## [0.4.5] - 2026-06-08

### Added

- **`iframe.page_wrapper_class` config.** Set it in `styleguide.yaml` and **every page render** is wrapped in `<div class="…">` — the project's structural shell (the `page-wrapper` sticky-footer flex column / `min-h-dvh` that the production layout puts around `header + main + footer`). Applied to `kind: page` only (never component / doc previews, so the full-height shell can't leak into a small preview), built through `create_attribute` (same class-escaping contract as the `<body>` line). Default `''` renders no wrapper, keeping the package framework-agnostic — Tailwind projects opt in, Bootstrap / custom consumers leave it blank. Completes the production-parity pair with `body_class`: `body_class` reproduces the page's `<body>`, `page_wrapper_class` reproduces the wrapper `<div>` — so a page preview matches production without each consumer hand-wrapping every `page/<name>/styleguide.twig`. Flows through the existing `iframe.*` passthrough (`Styleguide → Renderer → render-cell.twig`), no PHP changes.

- **Per-entry `body_class` metadata.** A component / page / doc can declare `body_class: "…"` in its front-comment metadata; the render iframe applies it to `<body>`, merged **after** the global `iframe.body_class` via `create_attribute({ class: [iframe.body_class, <entry>.body_class] })` (empty values dropped — no stray `class=""`). Lets a page mirror what its production layout puts on `<body>` (e.g. a dark brand background from an ACF `body_background_color`) instead of wrapping the page body in a styleguide-only `<div class="bg-… body-…">`. Parsed into the component record (so it also surfaces in `/api/*` + the CLI) and threaded through `Styleguide → Renderer → render-cell.twig`.

### Fixed

- **Static analysis & PHP 8.4 deprecations.** The typography translation helpers (`_xt` / `__t` / `_nt` / `_nxt`) now resolve their underlying Twig function callable through a guarded helper, clearing 9 PHPStan level-8 errors (`getFunction()` / `getCallable()` are nullable in Twig's signature) with no behaviour change — the fallback mirrors the identity stubs registered just above. PHPUnit now defines `<source>` and sets `ignoreIndirectDeprecations`, muting the implicitly-nullable-parameter deprecations emitted by the upstream `mundschenk-at/php-typography` (its latest release v6.7.0 is the ceiling of our `^6.0` constraint, so the deprecations are unfixable here); our own `src/` deprecations still surface.

## [0.4.4] - 2026-06-05

### Added

- **Typography-aware translation helpers `_xt` / `__t` / `_nt` / `_nxt`.** Same signatures as the WP `_x` / `__` / `_n` / `_nx` originals — `_xt`/`_nxt` require `context` and `_nt`/`_nxt` require `number` (no silent defaults that could mask a missing required argument) — but the translated result is piped through `|typography`, so long-form copy gets consistent typographic treatment without remembering `|typography` on every callsite (`_x` → `_xt` is a one-character opt-in). Each composes via `getFunction()/getFilter()->getCallable()` at call time, so the project's real translator (WP `_x()` etc.) and tuned typography settings win automatically; `is_safe: ['html']` mirrors the filter's contract. The WP-production (Timber) and Drupal sides land in parisek/timber-kit#42 and parisek/custom-components#87 with the same four signatures, so authoring stays portable across CMSes. (#21)

## [0.4.3] - 2026-06-04

### Added

- **Sidebar prefix tree.** Components whose display name shares a `<Prefix> - <Suffix>` shape are grouped into collapsible sidebar nodes (a prefix with ≥ 3 members), and children show the suffix only (`Article ▸ content / image / links`). Singletons and names without ` - ` stay flat with their full name. Groups are expanded by default, collapse state persists (`sg-groups`), and the active item's group auto-expands; a search query flattens the tree to full-name results. Purely presentational — derived from names at render time, no metadata/API change, so it benefits every downstream project automatically. (#38)

## [0.4.2] - 2026-06-04

### Fixed

- **Critical: the viewport-width toolbar never rendered for `responsive: true` entries** (regressed in 0.4.0). The `<template x-if>` gate called `$store.components.find(...)` directly inside the Alpine expression, which silently broke the render (no console error, gate logically true) — every component/page lost its resolution controls. Moved the lookup into a `toolbarVisible` getter so the template only reads a plain identifier. Added a browser e2e regression that asserts the toolbar actually renders (the previous suite only called `setPreset()` as a method, so a missing toolbar went unnoticed). (#36)

## [0.4.1] - 2026-06-04

### Fixed

- Entries with `responsive: false` now hide the viewport toolbar and pin the iframe preview to Full width, even when a fixed preview width was persisted from a previous route. (#34)

### Added

- **Search shortcut hint + toolbar reload.** The sidebar search box now renders the `⌘ K` hint (the Cmd/Ctrl+K focus keybind already existed); a new toolbar **reload** button re-fetches the `/api/*` catalogue and force-reloads the preview iframe (handy in local dev when a template changes). New `toolbar.reload` i18n key (cs/en).

## [0.4.0] - 2026-06-04

### Added

- **`doc` content kind** — a new first-class template kind alongside `component` and `page`. Doc templates live at `templates/doc/<name>/<name>.twig` (prefer `styleguide.twig` sibling, fallback `<name>.twig`). URL surface: `/styleguide/doc/<slug>` (SPA), `/styleguide/render/doc/<slug>` (bare iframe), `/styleguide/api/docs` (JSON list — same shape as `/api/pages`). The `@doc` Twig namespace is auto-registered when `templates/doc/` exists (doc templates reference `@doc` via `{% include %}` directly — there is no `doc_*()` helper). The kind is **optional**: absent `templates/doc/` → `/api/docs` returns `[]`, the DOKUMENTACE sidebar group still shows foundations + overview. New `Api\DocsEndpoint` class (`@internal`).
- **DOKUMENTACE sidebar group** — collapsible sidebar section grouping Foundations, Overview, and doc entries. Controlled by a new `nav.docs` i18n key (cs: `Dokumentace`, en: `Documentation`). The group is always present in the sidebar; doc entries appear below foundations + overview when `templates/doc/` is populated.
- **General `responsive` front-comment flag** — new optional boolean YAML metadata key applicable to component, page, and doc templates (default `true`). When set to `false`, the SPA hides the responsive-width toolbar for that entry, useful for docs or fixed-layout demos where viewport resizing has no meaning.

[Unreleased]: https://github.com/parisek/styleguide/compare/v1.45.1...HEAD
[1.45.1]: https://github.com/parisek/styleguide/compare/v1.45.0...v1.45.1
[1.45.0]: https://github.com/parisek/styleguide/compare/v1.44.2...v1.45.0
[1.44.2]: https://github.com/parisek/styleguide/compare/v1.44.1...v1.44.2
[1.44.1]: https://github.com/parisek/styleguide/compare/v1.44.0...v1.44.1
[1.44.0]: https://github.com/parisek/styleguide/compare/v1.43.0...v1.44.0
[1.43.0]: https://github.com/parisek/styleguide/compare/v1.42.1...v1.43.0
[1.42.1]: https://github.com/parisek/styleguide/compare/v1.42.0...v1.42.1
[1.42.0]: https://github.com/parisek/styleguide/compare/v1.41.0...v1.42.0
[1.41.0]: https://github.com/parisek/styleguide/compare/v1.40.0...v1.41.0
[1.40.0]: https://github.com/parisek/styleguide/compare/v1.39.0...v1.40.0
[1.39.0]: https://github.com/parisek/styleguide/compare/v1.38.2...v1.39.0
[1.38.2]: https://github.com/parisek/styleguide/compare/v1.38.1...v1.38.2
[1.38.1]: https://github.com/parisek/styleguide/compare/v1.38.0...v1.38.1
[1.38.0]: https://github.com/parisek/styleguide/compare/v1.37.1...v1.38.0
[1.37.1]: https://github.com/parisek/styleguide/compare/v1.37.0...v1.37.1
[1.37.0]: https://github.com/parisek/styleguide/compare/v1.36.0...v1.37.0
[1.36.0]: https://github.com/parisek/styleguide/compare/v1.35.0...v1.36.0
[1.35.0]: https://github.com/parisek/styleguide/compare/v1.34.0...v1.35.0
[1.34.0]: https://github.com/parisek/styleguide/compare/v1.33.0...v1.34.0
[1.33.0]: https://github.com/parisek/styleguide/compare/v1.32.0...v1.33.0
[1.32.0]: https://github.com/parisek/styleguide/compare/v1.31.0...v1.32.0
[1.31.0]: https://github.com/parisek/styleguide/compare/v1.30.1...v1.31.0
[1.30.1]: https://github.com/parisek/styleguide/compare/v1.30.0...v1.30.1
[1.30.0]: https://github.com/parisek/styleguide/compare/v1.29.2...v1.30.0
[1.29.2]: https://github.com/parisek/styleguide/compare/v1.29.1...v1.29.2
[1.29.1]: https://github.com/parisek/styleguide/compare/v1.29.0...v1.29.1
[1.29.0]: https://github.com/parisek/styleguide/compare/v1.28.1...v1.29.0
[1.28.1]: https://github.com/parisek/styleguide/compare/v1.28.0...v1.28.1
[1.28.0]: https://github.com/parisek/styleguide/compare/v1.27.0...v1.28.0
[1.27.0]: https://github.com/parisek/styleguide/compare/v1.26.0...v1.27.0
[1.26.0]: https://github.com/parisek/styleguide/compare/v1.25.0...v1.26.0
[1.25.0]: https://github.com/parisek/styleguide/compare/v1.24.0...v1.25.0
[1.24.0]: https://github.com/parisek/styleguide/compare/v1.23.0...v1.24.0
[1.23.0]: https://github.com/parisek/styleguide/compare/v1.22.0...v1.23.0
[1.22.0]: https://github.com/parisek/styleguide/compare/v1.21.0...v1.22.0
[1.21.0]: https://github.com/parisek/styleguide/compare/v1.20.0...v1.21.0
[1.20.0]: https://github.com/parisek/styleguide/compare/v1.19.0...v1.20.0
[1.19.0]: https://github.com/parisek/styleguide/compare/v1.18.2...v1.19.0
[1.18.2]: https://github.com/parisek/styleguide/compare/v1.18.1...v1.18.2
[1.18.1]: https://github.com/parisek/styleguide/compare/v1.18.0...v1.18.1
[1.18.0]: https://github.com/parisek/styleguide/compare/v1.17.0...v1.18.0
[1.17.0]: https://github.com/parisek/styleguide/compare/v1.16.2...v1.17.0
[1.16.2]: https://github.com/parisek/styleguide/compare/v1.16.1...v1.16.2
[1.16.1]: https://github.com/parisek/styleguide/compare/v1.16.0...v1.16.1
[1.16.0]: https://github.com/parisek/styleguide/compare/v1.15.0...v1.16.0
[1.15.0]: https://github.com/parisek/styleguide/compare/v1.14.0...v1.15.0
[1.14.0]: https://github.com/parisek/styleguide/compare/v1.13.1...v1.14.0
[1.13.1]: https://github.com/parisek/styleguide/compare/v1.13.0...v1.13.1
[1.13.0]: https://github.com/parisek/styleguide/compare/v1.12.0...v1.13.0
[1.12.0]: https://github.com/parisek/styleguide/compare/v1.11.0...v1.12.0
[1.11.0]: https://github.com/parisek/styleguide/compare/v1.10.2...v1.11.0
[1.10.2]: https://github.com/parisek/styleguide/compare/v1.10.1...v1.10.2
[1.10.1]: https://github.com/parisek/styleguide/compare/v1.10.0...v1.10.1
[1.10.0]: https://github.com/parisek/styleguide/compare/v1.9.0...v1.10.0
[1.9.0]: https://github.com/parisek/styleguide/compare/v1.8.3...v1.9.0
[1.8.3]: https://github.com/parisek/styleguide/compare/v1.8.2...v1.8.3
[1.8.2]: https://github.com/parisek/styleguide/compare/v1.8.1...v1.8.2
[1.8.1]: https://github.com/parisek/styleguide/compare/v1.8.0...v1.8.1
[1.8.0]: https://github.com/parisek/styleguide/compare/v1.7.2...v1.8.0
[1.7.2]: https://github.com/parisek/styleguide/compare/v1.7.1...v1.7.2
[1.7.1]: https://github.com/parisek/styleguide/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/parisek/styleguide/compare/v1.6.2...v1.7.0
[1.6.2]: https://github.com/parisek/styleguide/compare/v1.6.1...v1.6.2
[1.6.1]: https://github.com/parisek/styleguide/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/parisek/styleguide/compare/v1.5.1...v1.6.0
[1.5.1]: https://github.com/parisek/styleguide/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/parisek/styleguide/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/parisek/styleguide/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/parisek/styleguide/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/parisek/styleguide/compare/v1.1.2...v1.2.0
[1.1.2]: https://github.com/parisek/styleguide/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/parisek/styleguide/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/parisek/styleguide/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/parisek/styleguide/compare/v0.6.5...v1.0.0
[0.6.5]: https://github.com/parisek/styleguide/compare/v0.6.4...v0.6.5
[0.6.4]: https://github.com/parisek/styleguide/compare/v0.6.3...v0.6.4
[0.6.3]: https://github.com/parisek/styleguide/compare/v0.6.2...v0.6.3
[0.6.2]: https://github.com/parisek/styleguide/compare/v0.6.1...v0.6.2
[0.6.1]: https://github.com/parisek/styleguide/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/parisek/styleguide/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/parisek/styleguide/compare/v0.4.5...v0.5.0
[0.4.5]: https://github.com/parisek/styleguide/compare/v0.4.4...v0.4.5
[0.4.4]: https://github.com/parisek/styleguide/compare/v0.4.3...v0.4.4
[0.4.3]: https://github.com/parisek/styleguide/compare/v0.4.2...v0.4.3
[0.4.2]: https://github.com/parisek/styleguide/compare/v0.4.1...v0.4.2
[0.4.1]: https://github.com/parisek/styleguide/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/parisek/styleguide/compare/v0.3.14...v0.4.0
