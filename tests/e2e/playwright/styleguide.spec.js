import { test, expect } from '@playwright/test';

// Puts a link at the top of a preview iframe's body, as a page menu would have it.
async function addLink(frame, href, { target = null, id = 'sg-test-entry-link' } = {}) {
    // A frame that is still loading shows `about:blank` first, and its load
    // throws the link away with that document. Wait for the render itself.
    await expect.poll(() => frame.locator('body').evaluate(() => location.pathname.includes('/render/') && document.readyState === 'complete')).toBe(true);
    await frame.locator('body').evaluate((body, args) => {
        const link = document.createElement('a');
        link.setAttribute('href', args.href);
        if (args.target) link.setAttribute('target', args.target);
        link.id = args.id;
        link.textContent = args.id;
        link.style.cssText = 'display:block;position:relative;z-index:99999;background:#fff';
        body.prepend(link);
    }, { href, target, id });
}

test.describe('Styleguide SPA', () => {
    test('landing hydrates on Foundations, cs locale, sidebar shows translated labels', async ({ page }) => {
        // Replaces smoke-browser.sh section 1 (landing hydration).
        await page.goto('/styleguide/');
        await expect(page.locator('iframe').first()).toHaveAttribute('src', '/styleguide/render/foundations/index');
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(page.getByText('Přehled')).toBeVisible();
    });

    test('browser-tab favicon link is populated from the configured project.favicon', async ({ page }) => {
        // Producer/consumer integration guard: SpaConfigTest (PHP) proves
        // `favicon` lands in the #sg-config payload and documentChrome.spec.js
        // (Vitest) proves applyDocumentChrome() consumes it — but both passed
        // while the <link> stayed empty for 10 releases after the Vue rewrite
        // dropped the server-side tag patch without a client-side consumer.
        // Only a real-browser assert catches a missing wiring like that.
        await page.goto('/styleguide/');
        await expect(page.locator('#sg-favicon-tag')).toHaveAttribute('href', '/images/favicon.svg');
    });

    test('sidebar navigation updates the URL and the iframe src', async ({ page }) => {
        // Replaces smoke-browser.sh section 2 (navigation). Uses the "Sample
        // Doc" DOCS-section link rather than a component link simply because
        // Docs isn't part of the basic/blocks/gutenberg v-for loop -- still
        // exercises real router-push + iframe src reactivity end to end.
        await page.goto('/styleguide/');
        await page.getByRole('link', { name: 'Sample Doc', exact: true }).click();
        await expect(page).toHaveURL(/\/styleguide\/doc\/sample-doc$/);
        await expect(page.locator('iframe').first()).toHaveAttribute('src', '/styleguide/render/doc/sample-doc');
    });

    test('viewport toolbar renders for a responsive:true component', async ({ page }) => {
        // Replaces smoke-browser.sh section 3a (issue #36 regression guard).
        await page.goto('/styleguide/component/sample');
        await expect(page.getByTestId('viewport-trigger')).toBeVisible();
    });

    test('selecting the Tablet preset sets the trigger label to Tablet and 768 x 1024', async ({ page }) => {
        // Replaces smoke-browser.sh section 3 (width preset).
        await page.goto('/styleguide/component/sample');
        await page.getByTestId('viewport-trigger').click();
        await page.getByTestId('viewport-preset-tablet').click();
        await expect(page.getByTestId('viewport-trigger')).toContainText('Tablet');
        await expect(page.getByTestId('viewport-trigger')).toContainText('768');
    });

    test('a responsive:false doc hides the viewport dropdown and pins the preview to Full', async ({ page }) => {
        // Replaces smoke-browser.sh section 3b (issue #34 regression guard).
        // Deliberately visited AFTER the Tablet-preset test above in the SAME
        // spec file would race on shared persisted state across tests; each
        // Playwright test gets a fresh browser context by default, so
        // sg-preview-width from the previous test does not leak here.
        await page.goto('/styleguide/doc/sample-doc');
        await expect(page.getByTestId('viewport-trigger')).toHaveCount(0);
        const wrapper = page.getByTestId('iframe-wrapper');
        await expect(wrapper).toHaveCSS('width', /.+/); // sanity: element exists and is styled
        const style = await wrapper.getAttribute('style');
        expect(style).toContain('width: 100%');
    });

    // FIXED (task-12 follow-up, "fix round 1" in task-12-report.md): Sidebar.vue's
    // basic/blocks/gutenberg sections used to share
    //     <div v-for="section in [...]" v-show="items(section).length > 0">
    // Vue 3's v-show directive, applied to the SAME element as v-for, only
    // evaluated once at first render and never re-applied on later updates --
    // even though the sibling {{ items(section).length }} interpolation one
    // line down kept updating correctly. Real app boot calls `catalog.init()`
    // (async fetch) WITHOUT awaiting it before `app.mount()` (main.js), so the
    // very first render always saw 0 items for every category section --
    // v-show froze them at display:none forever, even after the fetch
    // resolved and populated the catalog. Fix: split into
    // `<template v-for>` wrapping an inner `<div v-show>` -- the template
    // itself carries no DOM node to freeze, so the inner div's v-show is a
    // normal (non-v-for) binding that re-evaluates on every update, matching
    // the legacy Alpine markup's `x-show` on the section wrapper.
    test('components are listed flat with their full names, no groups', async ({ page }) => {
        await page.goto('/styleguide/');
        await expect(page.getByRole('link', { name: 'Widget - one', exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: /^Widget/ })).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Gizmo', exact: true })).toBeVisible();
    });

    test('a search query keeps the full names', async ({ page }) => {
        // Same root cause as the fix above, now resolved: the "blocks"
        // section's wrapping div is no longer stuck at display:none from the
        // initial pre-fetch render.
        await page.goto('/styleguide/');
        await page.getByPlaceholder(/./).first().fill('widget');
        await expect(page.getByRole('link', { name: 'Widget - one', exact: true })).toBeVisible();
    });

    // Superseded (Task 5): ⌘K/Ctrl+K used to focus the sidebar's inline
    // filter input directly (useSearchShortcuts.js, retired). It now opens
    // the command palette instead -- the sidebar's own filter input keeps
    // its Esc-to-clear behavior, now scoped to itself (see
    // search-palette.spec.js's "sidebar filter independence" coverage for
    // that half of the contract, and Sidebar.spec.js for the unit-level
    // proof).
    test('Cmd+K opens the command palette; a second Cmd+K, or Escape, closes it', async ({ page }) => {
        await page.goto('/styleguide/');
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeHidden();

        await page.keyboard.press('Meta+k');
        await expect(dialog).toBeVisible();

        await page.keyboard.press('Meta+k');
        await expect(dialog).toBeHidden();

        await page.keyboard.press('Meta+k');
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
    });

    test('switching locale to en_US updates strings and <html lang>', async ({ page }) => {
        // Replaces smoke-browser.sh section 5. The switcher lists every
        // DISCOVERED `.mo` catalogue (tests/fixtures/translations/*.mo,
        // wired in tests/fixtures/index.php), not a hardcoded chrome-only
        // ['cs', 'en'] -- so the entry carries the full catalogue code
        // 'en_US', not the bare 'en'. Since the switcher became a dropdown
        // the codes are behind the trigger, so open it before picking.
        await page.goto('/styleguide/');
        await page.getByTestId('locale-trigger').click();
        await page.getByRole('option', { name: /en_US/ }).click();
        await expect(page.locator('html')).toHaveAttribute('lang', 'en_US');
        await expect(page.getByText('Overview')).toBeVisible();
    });

    test('switching to a discovered locale outside the chrome set still falls back to English chrome text', async ({ page }) => {
        // be_TEST is a real discovered catalogue (tests/fixtures/translations/)
        // with no chrome strings of its own (stores/i18n.js's SUPPORTED is
        // only ['cs', 'en']) -- proves the switcher offers it anyway and the
        // chrome degrades to English rather than refusing the pick.
        await page.goto('/styleguide/');
        await page.getByTestId('locale-trigger').click();
        // be_TEST has no entry in lib/localeNames.js's endonym map, so the
        // row is labelled with the raw code -- which is the documented
        // fallback, not a gap.
        await page.getByRole('option', { name: /be_TEST/ }).click();
        await expect(page.locator('html')).toHaveAttribute('lang', 'be_TEST');
        await expect(page.getByText('Overview')).toBeVisible();
    });

    test('two catalogues sharing a language keep their region on the trigger', async ({ page }) => {
        // tests/fixtures/translations/ ships both pt_PT and pt_BR. A bare
        // 'PT' on the closed trigger would be the same label for both, so
        // the switcher could not say which one is live. Region-qualified
        // only in this collision case -- 'CS' below stays two characters.
        await page.goto('/styleguide/');
        const trigger = page.getByTestId('locale-trigger');
        await expect(trigger).toHaveText(/^CS/);

        await trigger.click();
        await page.getByRole('option', { name: /pt_BR/ }).click();
        await expect(page.locator('html')).toHaveAttribute('lang', 'pt_BR');
        await expect(trigger).toHaveText(/^PT-BR/);

        await trigger.click();
        await page.getByRole('option', { name: /pt_PT/ }).click();
        await expect(trigger).toHaveText(/^PT-PT/);
    });

    test('the locale dropdown opens upward and closes on Escape', async ({ page }) => {
        // The switcher is pinned to the sidebar's bottom edge, so a panel
        // that opened downward would render off-screen. Assert the panel's
        // bottom sits at or above the trigger's top rather than asserting a
        // class name -- this is the behaviour, the class is the mechanism.
        await page.goto('/styleguide/');
        const trigger = page.getByTestId('locale-trigger');
        await trigger.click();

        const listbox = page.getByRole('listbox');
        await expect(listbox).toBeVisible();
        const panel = await listbox.boundingBox();
        const button = await trigger.boundingBox();
        expect(panel.y + panel.height).toBeLessThanOrEqual(button.y + 1);

        await page.keyboard.press('Escape');
        await expect(listbox).toBeHidden();
        await expect(trigger).toBeFocused();
    });

    test('drag-resizing the Custom-preset handle changes the emulated width', async ({ page }) => {
        await page.goto('/styleguide/component/sample');
        await page.getByTestId('viewport-trigger').click();
        await page.getByLabel(/Custom width|Vlastní šířka/).fill('500');
        await page.keyboard.press('Enter');
        // The dropdown popover stays open after Enter (only selecting a
        // preset auto-closes it) and its custom-width input sits directly
        // on top of the drag handle at this viewport size -- a real click
        // there hits the input, not the handle underneath (confirmed via
        // elementFromPoint()). Close the popover first by re-clicking the
        // trigger, same as a real user would before grabbing the handle.
        await page.getByTestId('viewport-trigger').click();
        const handle = page.getByTestId('drag-handle-right');
        const box = await handle.boundingBox();
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await page.mouse.down();
        await page.mouse.move(box.x + 100, box.y + box.height / 2, { steps: 10 });
        await page.mouse.up();
        await expect(page.getByTestId('viewport-trigger')).not.toContainText('500 px');
    });

    test('rotating a Mobile preset swaps the effective width/height', async ({ page }) => {
        // NOTE: the brief this spec was ported from assumed a single
        // data-testid="rotate-button" toggle. ViewportToolbar.vue actually
        // exposes the orientation control as a two-button portrait/landscape
        // segmented group (no rotate-button testid exists) -- a legitimate,
        // working feature, just modeled differently than the brief guessed.
        // Selecting the landscape button by its accessible name is the
        // correct way to drive the same behavior through the real DOM.
        await page.goto('/styleguide/component/sample');
        await page.getByTestId('viewport-trigger').click();
        await page.getByTestId('viewport-preset-mobile').click();
        await expect(page.getByTestId('viewport-trigger')).toContainText('375');
        // Selecting a preset auto-closes the dropdown (setPreset(); dropdownOpen
        // = false in ViewportToolbar.vue) -- reopen it to reach the
        // orientation control that lives inside the same popover.
        await page.getByTestId('viewport-trigger').click();
        await page.getByRole('button', { name: /Landscape|Na šířku/, exact: true }).click();
        await expect(page.getByTestId('viewport-trigger')).toContainText('667');
    });

    test('canvas mode navigates the top-level page to the render URL with canvas=1', async ({ page }) => {
        await page.goto('/styleguide/component/sample');
        await page.getByRole('button', { name: /Canvas/i }).click();
        await expect(page).toHaveURL(/canvas=1/);
    });

    test('a link to another entry inside the preview moves the SPA route, not just the iframe', async ({ page }) => {
        // #250: content links such as a page menu point at `/styleguide/page/<slug>`.
        // The click must change the URL, the sidebar and the iframe src together,
        // and keep `?locale=` (the link itself carries none).
        await page.goto('/styleguide/page/pricing?locale=en');
        const iframe = page.locator('iframe').first();
        await expect(iframe).toHaveAttribute('src', /\/styleguide\/render\/page\/pricing/);
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/contact');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/contact\?locale=en$/);
        await expect(iframe).toHaveAttribute('src', /\/styleguide\/render\/page\/contact/);
    });

    test('a link that names its own locale and theme wins over the frame', async ({ page }) => {
        await page.goto('/styleguide/page/pricing?locale=cs');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/contact?locale=en&theme=dark');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/contact\?locale=en$/);
        await expect(page.locator('iframe').first()).toHaveAttribute('src', /theme=dark/);
    });

    test('a link to the same entry with its own locale and theme moves the SPA too', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/pricing?locale=en&theme=dark');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/pricing\?locale=en$/);
        await expect(page.locator('iframe').first()).toHaveAttribute('src', /theme=dark&locale=en/);
        // The next render keeps both: the theme is the stored toggle, the locale the URL.
        await page.reload();
        await expect(page.locator('iframe').first()).toHaveAttribute('src', /theme=dark&locale=en/);
    });

    test('a native navigation that names a locale moves the SPA too', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        await page.frameLocator('iframe').first().locator('body')
            .evaluate(() => window.location.assign('/styleguide/render/page/pricing?locale=en'));
        await expect(page).toHaveURL(/\/styleguide\/page\/pricing\?locale=en$/);
    });

    test('a link to a place on another entry keeps its fragment', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/data-consumer#sgdata');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/data-consumer#sgdata$/);
        await expect(page.frameLocator('iframe').first().locator('#sgdata')).toBeAttached();
    });

    test('a link to a place on the same entry does not reload the preview', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/pricing#sg-test-entry-link');
        await frame.locator('body').evaluate(() => { window.sgMarker = 1; });
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/pricing$/);
        expect(await frame.locator('body').evaluate(() => window.sgMarker)).toBe(1);
    });

    test('a fragment link in a render with <base href> scrolls in place (#289)', async ({ page }) => {
        // The fixture sets `iframe.base_href: /`, so the browser resolves a bare
        // `#x` to the site root. The render relay turns the click into a
        // fragment navigation of the render. With a dark theme the frame URL
        // carries a query, so the click must not move the route either.
        for (const dark of [false, true]) {
            await page.goto('/styleguide/doc/sample-doc');
            if (dark) await page.getByTestId('iframe-theme-toggle').click();
            const iframe = page.locator('iframe').first();
            await expect(iframe).toHaveAttribute('src', dark ? /theme=dark/ : '/styleguide/render/doc/sample-doc');
            const frame = page.frameLocator('iframe').first();
            // The markup is the template's own.
            await expect(frame.locator('#sg-fragment-link')).toHaveAttribute('href', '#sg-fragment-target');
            await frame.locator('body').evaluate(() => {
                window.sgMarker = 1;
                window.addEventListener('hashchange', () => { window.sgHashChanged = true; });
            });
            await frame.locator('#sg-fragment-link').click();
            await expect(page).toHaveURL(/\/styleguide\/doc\/sample-doc$/);
            expect(await frame.locator('body').evaluate(() => window.sgMarker)).toBe(1);
            expect(await frame.locator('body').evaluate(() => location.pathname)).toBe('/styleguide/render/doc/sample-doc');
            await expect(frame.locator('#sg-fragment-target')).toBeInViewport();
            await expect.poll(() => frame.locator('body').evaluate(() => window.sgHashChanged === true)).toBe(true);
            await expect(frame.locator('#sg-fragment-target:target')).toHaveCount(1);
        }
    });

    test('a fragment link in a top-level render with <base href> stays on the render (#289)', async ({ page }) => {
        await page.goto('/styleguide/render/doc/sample-doc?canvas=1');
        await page.locator('#sg-fragment-link').click();
        await expect(page).toHaveURL(/\/styleguide\/render\/doc\/sample-doc\?canvas=1#sg-fragment-target$/);
        await expect(page.locator('#sg-fragment-target')).toBeInViewport();
    });

    for (const navigation of [true, false]) {
        test(`a project handler that prevents the default keeps the fragment click${navigation ? '' : ' without the Navigation API'} (#289)`, async ({ page }) => {
            if (!navigation) await page.addInitScript(() => { Object.defineProperty(window, 'navigation', { value: undefined }); });
            await page.goto('/styleguide/render/doc/sample-doc');
            // A smooth-scroll handler that moves the URL itself.
            await page.locator('#sg-fragment-link').evaluate((link) => {
                link.addEventListener('click', (event) => {
                    event.preventDefault();
                    window.sgOwn = true;
                    history.pushState(null, '', link.getAttribute('href'));
                });
                window.addEventListener('hashchange', () => { window.sgHashChanged = true; });
            });
            await page.locator('#sg-fragment-link').click();
            await expect.poll(() => page.evaluate(() => window.sgOwn === true)).toBe(true);
            // The project's own pushState, resolved against the `<base>`, as it
            // would be. The relay does not turn it into a fragment navigation.
            expect(await page.evaluate(() => location.href)).toMatch(/^https?:\/\/[^/]+\/#sg-fragment-target$/);
            expect(await page.evaluate(() => window.sgHashChanged === true)).toBe(false);
        });
    }

    for (const navigation of [true, false]) {
        test(`a project handler that only prevents the default leaves the render as it is${navigation ? '' : ' without the Navigation API'} (#289)`, async ({ page }) => {
            if (!navigation) await page.addInitScript(() => { Object.defineProperty(window, 'navigation', { value: undefined }); });
            await page.goto('/styleguide/render/doc/sample-doc');
            await page.locator('#sg-fragment-link').evaluate((link) => {
                link.addEventListener('click', (event) => { event.preventDefault(); window.sgOwn = true; });
            });
            await page.locator('#sg-fragment-link').click();
            await expect.poll(() => page.evaluate(() => window.sgOwn === true)).toBe(true);
            expect(await page.evaluate(() => location.href)).toMatch(/\/styleguide\/render\/doc\/sample-doc$/);
        });
    }

    test('a project navigate listener runs before the relay and does not throw (#289)', async ({ page }) => {
        const errors = [];
        // The fixture ships no project script; WebKit reports its 404 as an error.
        page.on('pageerror', (error) => { if (!error.message.includes('/dist/js/script.js')) errors.push(error.message); });
        await page.goto('/styleguide/render/doc/sample-doc');
        await page.evaluate(() => {
            window.sgSeen = [];
            navigation.addEventListener('navigate', (event) => {
                window.sgSeen.push(event.defaultPrevented);
            });
        });
        await page.locator('#sg-fragment-link').click();
        await expect(page).toHaveURL(/\/styleguide\/render\/doc\/sample-doc#sg-fragment-target$/);
        // The project saw the link's navigation before the relay cancelled it.
        expect((await page.evaluate(() => window.sgSeen))[0]).toBe(false);
        expect(errors).toEqual([]);
    });

    test('a link to a place in the same dark render scrolls and keeps the route (#289)', async ({ page }) => {
        // The full render URL with a fragment names this document. The frame URL
        // carries `?theme=dark`, so the SPA used to move the route to the same
        // entry, and the frame reloaded without its fragment.
        await page.goto('/styleguide/doc/sample-doc');
        await page.getByTestId('iframe-theme-toggle').click();
        await expect(page.locator('iframe').first()).toHaveAttribute('src', /theme=dark/);
        const frame = page.frameLocator('iframe').first();
        const here = await frame.locator('body').evaluate(() => location.href.split('#')[0]);
        await addLink(frame, `${here}#sg-fragment-target`);
        await frame.locator('body').evaluate(() => { window.sgMarker = 1; });
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/doc\/sample-doc$/);
        expect(await frame.locator('body').evaluate(() => window.sgMarker)).toBe(1);
        await expect(frame.locator('#sg-fragment-target')).toBeInViewport();
    });

    // Each case adds one link to the render, clicks it and expects the render
    // to stay with `#sg-fragment-target`. `navigation: false` hides the
    // Navigation API, so the click fallback of the relay runs.
    const relayCases = {
        'a repeat click': async (page) => {
            await page.locator('#sg-fragment-link').click();
            await page.evaluate(() => { window.scrollTo(0, 0); });
            return '#sg-fragment-link';
        },
        'a handler on the link that stops propagation': async (page) => {
            await page.evaluate(() => document.getElementById('sg-fragment-link')
                .addEventListener('click', (event) => event.stopPropagation()));
            return '#sg-fragment-link';
        },
        'an ancestor that stops propagation in the capture phase': async (page) => {
            await page.evaluate(() => document.querySelector('article')
                .addEventListener('click', (event) => event.stopPropagation(), true));
            return '#sg-fragment-link';
        },
        'a child of the link that stops propagation': async (page) => {
            await page.evaluate(() => {
                const link = document.getElementById('sg-fragment-link');
                link.innerHTML = '<span id="sg-case">To the end</span>';
                document.getElementById('sg-case').addEventListener('click', (event) => event.stopPropagation());
            });
            return '#sg-case';
        },
        'an ancestor that stops propagation': async (page) => {
            await page.evaluate(() => document.querySelector('article')
                .addEventListener('click', (event) => event.stopPropagation()));
            return '#sg-fragment-link';
        },
        'an SVG link': async (page) => {
            await page.evaluate(() => {
                const ns = 'http://www.w3.org/2000/svg';
                const svg = document.createElementNS(ns, 'svg');
                svg.setAttribute('width', '200');
                svg.setAttribute('height', '40');
                const a = document.createElementNS(ns, 'a');
                a.setAttribute('href', '#sg-fragment-target');
                a.id = 'sg-case';
                const rect = document.createElementNS(ns, 'rect');
                rect.setAttribute('width', '200');
                rect.setAttribute('height', '40');
                a.appendChild(rect);
                svg.appendChild(a);
                document.body.prepend(svg);
            });
            return '#sg-case rect';
        },
        'a link in an open shadow root': async (page) => {
            await page.evaluate(() => {
                const host = document.createElement('div');
                host.id = 'sg-case';
                host.attachShadow({ mode: 'open' }).innerHTML = '<a href="#sg-fragment-target">In shadow</a>';
                document.body.prepend(host);
            });
            return '#sg-case >> text=In shadow';
        },
        'a link in nested open shadow roots': async (page) => {
            await page.evaluate(() => {
                const host = document.createElement('div');
                host.id = 'sg-case';
                const inner = document.createElement('div');
                host.attachShadow({ mode: 'open' }).append(inner);
                inner.attachShadow({ mode: 'open' }).innerHTML = '<a href="#sg-fragment-target">In nested shadow</a>';
                document.body.prepend(host);
            });
            return '#sg-case >> text=In nested shadow';
        },
        'a link in a render with a form named host': async (page) => {
            // `document.host` is then the form, not undefined.
            await page.evaluate(() => {
                const form = document.createElement('form');
                form.name = 'host';
                document.body.prepend(form);
            });
            return '#sg-fragment-link';
        },
        'an SVG link with only xlink:href': async (page) => {
            await page.evaluate(() => {
                const ns = 'http://www.w3.org/2000/svg';
                const svg = document.createElementNS(ns, 'svg');
                svg.setAttribute('width', '200');
                svg.setAttribute('height', '40');
                const a = document.createElementNS(ns, 'a');
                a.setAttributeNS('http://www.w3.org/1999/xlink', 'xlink:href', '#sg-fragment-target');
                a.id = 'sg-case';
                const rect = document.createElementNS(ns, 'rect');
                rect.setAttribute('width', '200');
                rect.setAttribute('height', '40');
                a.appendChild(rect);
                svg.appendChild(a);
                document.body.prepend(svg);
            });
            return '#sg-case rect';
        },
        'an image map area': async (page) => {
            await page.evaluate(() => {
                const map = document.createElement('map');
                map.name = 'sg-map';
                map.innerHTML = '<area id="sg-case" shape="rect" coords="0,0,200,40" href="#sg-fragment-target" alt="To the end">';
                const img = document.createElement('img');
                img.useMap = '#sg-map';
                img.width = 200;
                img.height = 40;
                img.id = 'sg-map-img';
                img.src = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="200" height="40"/%3E';
                document.body.prepend(map, img);
            });
            return '#sg-map-img';
        },
    };
    const navigationOnlyCases = {
        'a handler that dispatches another click first (a menu that closes itself)': async (page) => {
            await page.evaluate(() => {
                const toggle = document.createElement('button');
                toggle.id = 'sg-menu-toggle';
                toggle.addEventListener('click', () => { window.sgToggled = true; });
                document.body.prepend(toggle);
                document.getElementById('sg-fragment-link').addEventListener('click', () => toggle.click());
            });
            return '#sg-fragment-link';
        },
        'a handler that blocks for more than a second': async (page) => {
            await page.evaluate(() => document.getElementById('sg-fragment-link').addEventListener('click', () => {
                const until = Date.now() + 1200;
                while (Date.now() < until) { /* busy */ }
            }));
            return '#sg-fragment-link';
        },
        'a handler that moves the URL with replaceState first': async (page) => {
            await page.evaluate(() => document.getElementById('sg-fragment-link')
                .addEventListener('click', () => history.replaceState(null, '', `${location.pathname}?tab=1`)));
            return '#sg-fragment-link';
        },
        'a handler on the link that stops immediate propagation': async (page) => {
            await page.evaluate(() => document.getElementById('sg-fragment-link')
                .addEventListener('click', (event) => event.stopImmediatePropagation()));
            return '#sg-fragment-link';
        },
    };
    for (const navigation of [true, false]) {
        const cases = navigation ? { ...relayCases, ...navigationOnlyCases } : relayCases;
        for (const [name, arrange] of Object.entries(cases)) {
            test(`the render relay keeps ${name} in the render${navigation ? '' : ' without the Navigation API'} (#289)`, async ({ page }) => {
                const errors = [];
                // The fixture ships no project script; WebKit reports its 404 as an error.
                page.on('pageerror', (error) => { if (!error.message.includes('/dist/js/script.js')) errors.push(error.message); });
                if (!navigation) await page.addInitScript(() => { Object.defineProperty(window, 'navigation', { value: undefined }); });
                await page.goto('/styleguide/render/doc/sample-doc');
                const selector = await arrange(page);
                await page.evaluate(() => {
                    window.sgSeen = null;
                    window.addEventListener('click', (event) => { window.sgSeen = event.defaultPrevented; });
                });
                await page.locator(selector).click();
                await expect(page).toHaveURL(/\/styleguide\/render\/doc\/sample-doc(\?tab=1)?#sg-fragment-target$/);
                await expect(page.locator('#sg-fragment-target')).toBeInViewport();
                if (navigation && !name.includes('propagation')) {
                    // The project sees the click as on the live site.
                    expect(await page.evaluate(() => window.sgSeen)).toBe(false);
                }
                expect(errors).toEqual([]);
            });
        }
    }

    test('a relative entry link resolves against the iframe <base href>, and Back returns', async ({ page }) => {
        // The fixture sets `iframe.base_href: /`, so `styleguide/page/contact`
        // means /styleguide/page/contact for the browser, not a path below the render.
        await page.goto('/styleguide/page/pricing');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, 'styleguide/page/contact');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/contact$/);
        await page.goBack();
        await expect(page).toHaveURL(/\/styleguide\/page\/pricing$/);
        await expect(page.locator('iframe').first()).toHaveAttribute('src', '/styleguide/render/page/pricing');
    });

    test('a link inside a variant grid tile moves the SPA route', async ({ page }) => {
        await page.goto('/styleguide/component/multi');
        await expect(page.getByTestId('variant-tile').first()).toBeVisible();
        const frame = page.getByTestId('variant-grid').frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/contact');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/contact$/);
    });

    test('a link inside a compare column moves the SPA route', async ({ page }) => {
        await page.goto('/styleguide/component/gizmo');
        await page.getByTestId('viewport-trigger').click();
        await page.getByTestId('compare-project-widths').click();
        await page.keyboard.press('Escape');
        const frame = page.getByTestId('compare-strip').frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/contact');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/contact$/);
    });

    test('a link inside an active board frame moves the SPA route', async ({ page }) => {
        await page.goto('/styleguide/grid?view=board');
        const board = page.getByTestId('board-frame').first();
        await expect(board.locator('iframe')).toHaveCount(1);
        await board.click();
        await board.click();
        const frame = board.frameLocator('iframe');
        await addLink(frame, '/styleguide/page/contact');
        await frame.locator('#sg-test-entry-link').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/contact$/);
    });

    for (const kind of ['svg', 'shadow']) {
        test(`an entry link in ${kind === 'svg' ? 'an SVG' : 'an open shadow root'} moves the SPA route and keeps history (#291)`, async ({ page }) => {
            await page.goto('/styleguide/page/pricing');
            const frame = page.frameLocator('iframe').first();
            await addLink(frame, '#unused');
            await frame.locator('body').evaluate((body, k) => {
                if (k === 'svg') {
                    const ns = 'http://www.w3.org/2000/svg';
                    const svg = document.createElementNS(ns, 'svg');
                    svg.setAttribute('width', '200');
                    svg.setAttribute('height', '40');
                    svg.style.cssText = 'display:block;position:relative;z-index:99999';
                    const a = document.createElementNS(ns, 'a');
                    a.setAttribute('href', '/styleguide/page/contact');
                    const rect = document.createElementNS(ns, 'rect');
                    rect.setAttribute('width', '200');
                    rect.setAttribute('height', '40');
                    rect.id = 'sg-case';
                    a.appendChild(rect);
                    svg.appendChild(a);
                    body.prepend(svg);
                } else {
                    const host = document.createElement('div');
                    host.id = 'sg-case-host';
                    host.style.cssText = 'display:block;position:relative;z-index:99999;background:#fff';
                    host.attachShadow({ mode: 'open' }).innerHTML = '<a href="/styleguide/page/contact">Contact in shadow</a>';
                    body.prepend(host);
                }
            }, kind);
            await (kind === 'svg' ? frame.locator('#sg-case') : frame.locator('#sg-case-host').getByText('Contact in shadow')).click();
            await expect(page).toHaveURL(/\/styleguide\/page\/contact$/);
            await page.goBack();
            await expect(page).toHaveURL(/\/styleguide\/page\/pricing$/);
        });
    }

    test('an entry link under <base target="_blank"> is left to the browser (#291)', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/contact');
        await frame.locator('body').evaluate(() => {
            const base = document.querySelector('base') ?? document.head.appendChild(document.createElement('base'));
            base.setAttribute('target', '_blank');
        });
        const [popup] = await Promise.all([page.waitForEvent('popup'), frame.locator('#sg-test-entry-link').click()]);
        await popup.close();
        await expect(page).toHaveURL(/\/styleguide\/page\/pricing$/);
    });

    test('a link opened in a new tab or to the same entry is left to the browser', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        const frame = page.frameLocator('iframe').first();
        await addLink(frame, '/styleguide/page/contact', { target: '_blank', id: 'sg-blank' });
        await addLink(frame, '#top', { id: 'sg-self' });
        const [popup] = await Promise.all([page.waitForEvent('popup'), frame.locator('#sg-blank').click()]);
        await popup.close();
        await frame.locator('#sg-self').click();
        await expect(page).toHaveURL(/\/styleguide\/page\/pricing$/);
    });

    test('an iframe navigation the click handler did not see still moves the SPA route', async ({ page }) => {
        await page.goto('/styleguide/page/pricing');
        await expect(page.locator('iframe').first()).toHaveAttribute('src', '/styleguide/render/page/pricing');
        await page.frameLocator('iframe').first().locator('body')
            .evaluate(() => window.location.assign('/styleguide/page/contact'));
        await expect(page).toHaveURL(/\/styleguide\/page\/contact$/);
        await expect(page.locator('iframe').first()).toHaveAttribute('src', '/styleguide/render/page/contact');
    });

    test('the iframe theme toggle appends ?theme=dark to the iframe src and toggles it back off', async ({ page }) => {
        // Regression guard for the dark-iframe-theme-resets-on-navigation fix:
        // useViewportPreset.js's iframeSrc computed only appends ?theme=dark
        // when ui.iframeTheme === 'dark' (never emits ?theme=light for the
        // default case), so the two toggle directions assert opposite things
        // -- src contains the param vs. src has no such param at all.
        await page.goto('/styleguide/component/sample');
        const iframe = page.locator('iframe').first();
        const toggle = page.getByTestId('iframe-theme-toggle');

        await expect(iframe).toHaveAttribute('src', '/styleguide/render/component/sample');
        await toggle.click();
        await expect(iframe).toHaveAttribute('src', /\?theme=dark$/);
        await expect(page.frameLocator('iframe').first().locator('html')).toHaveClass(/dark/);

        await toggle.click();
        await expect(iframe).toHaveAttribute('src', '/styleguide/render/component/sample');
    });

    test('the Fields drawer lists a component\'s declared fields once expanded', async ({ page }) => {
        await page.goto('/styleguide/component/with-fields');
        const drawerToggle = page.getByRole('button', { name: /Fields|Pole/ });
        await expect(drawerToggle).toContainText('3');
        await drawerToggle.click();
        await expect(page.getByText('title', { exact: true })).toBeVisible();
        await expect(page.getByText('label', { exact: true })).toBeVisible();
    });

    test('sidebar buckets cover all renderable components (and pages)', async ({ page, request }) => {
        // Restores the legacy suite's named regression guard from
        // smoke-browser.sh section 1 ("sidebar buckets cover all renderable
        // components"), dropped when this spec replaced it. Protects against
        // silent category-bucket drops: sectionOf() in catalog.js maps every
        // component into exactly one of basic/blocks/gutenberg, so the sum of
        // links rendered across those three sidebar sections must equal the
        // count of renderable components (has_styleguide !== false) returned
        // by the API — an unrecognised/mistyped category label must never
        // make a component vanish from the sidebar entirely.
        const components = await (await request.get('/styleguide/api/components')).json();
        const pages = await (await request.get('/styleguide/api/pages')).json();
        const renderableComponents = components.filter((c) => c.has_styleguide !== false).length;
        const renderablePages = pages.filter((p) => p.has_styleguide !== false).length;

        // Seed the persisted section-collapse state *before* the SPA boots so
        // every section (basic/blocks/gutenberg/pages) starts expanded --
        // matches the localStorage shape usePersistedRef('sg-sections', ...)
        // reads in Sidebar.vue. Cheaper and less brittle than clicking each
        // section's collapse toggle (which would need to detect the button's
        // current state to stay idempotent, since a second click re-collapses
        // it); v-show keeps collapsed content in the DOM either way, but this
        // also proves the UI can actually reveal every link once expanded.
        await page.addInitScript(() => {
            localStorage.setItem('sg-sections', JSON.stringify({
                docs: true, basic: true, blocks: true, gutenberg: true, pages: true,
            }));
        });
        await page.goto('/styleguide/');

        // Sidebar.vue's <nav> renders five direct <div> children in a fixed
        // order: docs, then basic/blocks/gutenberg (the `template v-for`
        // section trio), then pages. Scoping by position (rather than text)
        // sidesteps locale-dependent header labels entirely.
        const sectionDivs = page.locator('aside nav > div');
        const countLinks = (index) => sectionDivs.nth(index).locator('a').count();

        // Counting raw <a> elements (not getByRole('link')): the component
        // sections are flat lists now, one link per component.
        const basicLinks = await countLinks(1);
        const blocksLinks = await countLinks(2);
        const gutenbergLinks = await countLinks(3);
        const pagesLinks = await countLinks(4);

        expect(basicLinks + blocksLinks + gutenbergLinks).toBe(renderableComponents);
        expect(pagesLinks).toBe(renderablePages);
    });

    test('clicking the theme toggle flips <html class="dark"> live, without a reload', async ({ page }) => {
        // Regression guard for the dead theme toggle: theme.js's apply()
        // used to only run once implicitly via the FOUC-prevention inline
        // script at boot — clicking the toggle updated the store's `mode`
        // and the icon, but never touched <html>'s classList until a hard
        // reload. init() now wires a watch() so this must update live.
        await page.goto('/styleguide/');
        const html = page.locator('html');
        const toggle = page.getByRole('button', { name: /Toggle theme|Přepnout vzhled/ });

        // cycle: system -> light -> dark -> system, deterministically driving
        // to a known 'dark' state regardless of the OS/browser's own
        // prefers-color-scheme (Playwright's default is light).
        await toggle.click(); // -> light
        await expect(html).not.toHaveClass(/dark/);
        await toggle.click(); // -> dark
        await expect(html).toHaveClass(/dark/);
        await toggle.click(); // -> system (light, since the test runner has no dark OS pref)
        await expect(html).not.toHaveClass(/dark/);
    });

    // Variant-switcher e2e coverage (deep links, client-side nav reset,
    // toggle -> iframe src/content, unknown-variant fallback) lives in
    // variants.spec.js -- one home for that feature, no duplicated coverage
    // here.

    test('standalone render shows the back-bar; the same render inside the SPA iframe hides it', async ({ page }) => {
        // Replaces smoke-browser.sh section 6 — render-cell.twig's back-bar is
        // plain PHP/Twig + vanilla JS, entirely untouched by this rewrite;
        // ported here so the full parity checklist lives in one suite.
        await page.goto('/styleguide/render/component/sample');
        const bar = page.locator('#sg-standalone-bar');
        await expect(bar).toBeVisible();
        await expect(bar.locator('a')).toHaveAttribute('href', '/styleguide/component/sample');

        await page.goto('/styleguide/component/sample');
        const frame = page.frameLocator('iframe').first();
        await expect(frame.locator('#sg-standalone-bar')).toBeHidden();
    });

    test('/fields lists definition-kit fields and clicks through to the component with the drawer open', async ({ page }) => {
        await page.goto('/styleguide/fields');
        // canonical label rendered from the sibling defkit-card.yaml
        await expect(page.getByText('Nadpis')).toBeVisible();
        // filter narrows to the media field
        await page.getByTestId('fields-filter').fill('media');
        await expect(page.getByText('Obrázek')).toBeVisible();
        await expect(page.getByText('Nadpis')).not.toBeVisible();
        await page.getByTestId('fields-filter').fill('');
        // click-through: component heading → preview with drawer expanded.
        // Scoped to <main> because the fixture is now sidebar-listed too
        // (has_styleguide: true, needed for the /fields + sidebar tests
        // below to see it at all) -- an unscoped getByRole('link', { name:
        // 'Defkit Card' }) matches both the sidebar entry and the overview
        // heading link, a strict-mode violation.
        await page.locator('main').getByRole('link', { name: 'Defkit Card' }).click();
        await expect(page).toHaveURL(/\/styleguide\/component\/defkit-card\?fields=1$/);
        await expect(page.getByRole('cell', { name: 'Nadpis' })).toBeVisible(); // drawer already open
    });

    test('sidebar shows the Fields entry when the catalog declares fields', async ({ page }) => {
        await page.goto('/styleguide/');
        await expect(page.getByRole('link', { name: 'Pole' })).toBeVisible();
    });
});
