import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

// The measured half of PRODUCT.md, "Accessibility and inclusion": axe-core
// checks the chrome against WCAG 2.x A and AA on every screen, in both
// themes, at a phone, a tablet and two desktop widths. `iframes: false`: the document in
// a preview belongs to the project (the frame itself, and its name, is ours).
const WCAG_AA = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const WIDTHS = [390, 860, 1100, 1440];

// A narrow screen starts with the sidebar closed.
async function openSidebar(page) {
    const toggle = page.locator('main button[aria-expanded]').first();
    if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
    await expect(page.locator('aside')).toBeInViewport();
}

const openWidthMenu = (page) => page.getByTestId('viewport-trigger').click();

const SCREENS = [
    ['landing', '/styleguide/'],
    ['overview', '/styleguide/overview'],
    ['grid of all entries', '/styleguide/grid'],
    ['fields overview', '/styleguide/fields'],
    ['foundations', '/styleguide/foundations'],
    ['component preview', '/styleguide/component/gizmo'],
    ['open sidebar', '/styleguide/component/gizmo', openSidebar],
    ['variant grid', '/styleguide/component/multi'],
    ['language menu', '/styleguide/component/gizmo', async (page) => {
        await openSidebar(page);
        await page.getByTestId('locale-trigger').click();
        await expect(page.getByRole('listbox')).toBeVisible();
    }],
    ['tile density menu', '/styleguide/component/multi', (page) => page.getByTestId('variant-columns-trigger').click()],
    ['list of problems', '/styleguide/component/gizmo', async (page) => {
        await openSidebar(page);
        await page.getByRole('button', { name: /problémy|problems/i }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
    }],
    ['width menu', '/styleguide/component/gizmo', openWidthMenu],
    ['compare', '/styleguide/component/gizmo', async (page) => {
        await openWidthMenu(page);
        await page.getByTestId('compare-project-widths').click();
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('compare-strip')).toBeVisible();
    }],
    ['fields drawer', '/styleguide/component/with-fields?fields=1'],
    ['source drawer', '/styleguide/component/multi?variant=dark-bg', async (page) => {
        await page.getByTestId('source-drawer-toggle').click();
        await expect(page.getByTestId('source-code')).toBeVisible();
    }],
    ['command palette', '/styleguide/component/gizmo', async (page) => {
        await page.keyboard.press('Control+k');
        await page.getByRole('combobox').fill('sa');
        await expect(page.getByRole('option').first()).toBeVisible();
    }],
];

async function boot(page, url) {
    // A narrow width stores a closed sidebar: without this, every later width
    // of the same test is measured without it.
    await page.addInitScript(() => localStorage.removeItem('sg-sidebar-open'));
    await page.goto(url);
    await expect(page.locator('[aria-hidden="true"][inert]')).toHaveCount(0);
}

// One line per finding, so a failure names the rule, the element and the why.
const report = (violations) => violations.flatMap((v) => v.nodes.map((n) => `${v.id}: ${n.target.join(' ')}: ${n.any[0]?.message ?? n.failureSummary}`));

for (const theme of ['light', 'dark']) {
    test.describe(`WCAG AA, ${theme} theme`, () => {
        test.use({ colorScheme: theme, contextOptions: { reducedMotion: 'reduce' } });
        for (const [name, url, act] of SCREENS) {
            test(name, async ({ page }) => {
                for (const width of WIDTHS) {
                    await page.setViewportSize({ width, height: 900 });
                    await boot(page, url);
                    // The sidebar is part of the picture where it has a column.
                    if (width >= 1024) await expect(page.locator('aside')).toBeInViewport();
                    await act?.(page);
                    // A colour transition in flight reads as a wrong colour.
                    await page.evaluate(() => Promise.all(document.getAnimations()
                        .filter((a) => a instanceof CSSTransition).map((a) => a.finished.catch(() => {}))));
                    const { violations } = await new AxeBuilder({ page }).options({ runOnly: { type: 'tag', values: WCAG_AA }, iframes: false }).analyze();
                    expect.soft(report(violations), `${width} px`).toEqual([]);
                }
            });
        }
    });
}

// axe-core does not decide on a text of one character, nor on a generated
// one, so their colours are compared with the tokens that pass.
test('the counts and the line numbers use a colour that passes', async ({ page }) => {
    await boot(page, '/styleguide/component/multi?variant=dark-bg');
    const [count, muted] = await page.getByTestId('sidebar-variant-count').first().evaluate((el) => {
        const ref = el.appendChild(document.createElement('i'));
        ref.style.color = 'var(--ui-muted)';
        const both = [getComputedStyle(el).color, getComputedStyle(ref).color];
        ref.remove();
        return both;
    });
    expect(count).toBe(muted);
    await page.getByTestId('source-drawer-toggle').click();
    const [number, light] = await page.locator('.sg-code-line').first().evaluate((el) => {
        const ref = el.appendChild(document.createElement('i'));
        ref.style.color = 'var(--color-zinc-400)';
        return [getComputedStyle(el, '::before').color, getComputedStyle(ref).color];
    });
    expect(number).toBe(light);
});

test.describe('keyboard walk', () => {
    // Tab from the top, or from the control that opened the menu or drawer, to
    // the end of the page, past the previews (their content belongs to the
    // project): every stop is on screen and shows a whole ring, the browser's
    // own or ours. Not
    // the two modals: the palette holds one stop and has its own test below,
    // and the browser keeps the focus in the list of problems.
    for (const [name, url, act] of SCREENS.filter(([n]) => !['command palette', 'list of problems'].includes(n))) {
        test(`every stop is visible and shows its focus: ${name}`, async ({ page }) => {
            await boot(page, url);
            await act?.(page);
            await page.locator('iframe').evaluateAll((frames) => frames.forEach((f) => { f.tabIndex = -1; }));
            const bad = [];
            const seen = [];
            let end = 'the limit of the loop';
            // A menu and a drawer may take the focus when they open: that is stop one.
            const opened = act ? await page.evaluate(() => document.activeElement !== document.body) : false;
            for (let i = 0; i < 300; i += 1) {
                if (i > 0 || !opened) await page.keyboard.press('Tab');
                // The act was a click, after which the browser shows no ring:
                // give the same stop its focus again as the keyboard would.
                else {
                    await page.keyboard.press('Shift');
                    await page.evaluate(() => {
                        const el = document.activeElement;
                        el.blur();
                        el.focus({ focusVisible: true });
                    });
                }
                const stop = await page.evaluate(() => {
                    const el = document.activeElement;
                    if (!el || el === document.body || el.tagName === 'IFRAME') return { end: el?.tagName ?? 'none' };
                    const box = el.getBoundingClientRect();
                    // A stretched link draws its ring on the tile around it.
                    const ringNode = [el, el.closest('[data-testid="grid-tile"]')].filter(Boolean).find((node) => {
                        const style = getComputedStyle(node);
                        return (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0 && !/^rgba\(.*, 0\)$|^transparent$/.test(style.outlineColor)) || /0px 0px 0px [1-9]/.test(style.boxShadow);
                    });
                    // An open list keeps the focus and marks its active option.
                    const option = document.getElementById(el.getAttribute('aria-activedescendant'));
                    const marked = Boolean(option) && !/^rgba\(.*, 0\)$|^transparent$/.test(getComputedStyle(option).backgroundColor);
                    const ringed = Boolean(ringNode) || marked;
                    // An ancestor that clips must leave room for the ring.
                    const own = getComputedStyle(ringNode ?? el);
                    const ringBox = (ringNode ?? el).getBoundingClientRect();
                    const reach = own.outlineStyle === 'none'
                        ? Math.max(0, ...[...own.boxShadow.matchAll(/0px 0px 0px ([\d.]+)px(?! inset)/g)].map((m) => parseFloat(m[1])))
                        : parseFloat(own.outlineWidth) + parseFloat(own.outlineOffset);
                    let cut = '';
                    for (let node = (ringNode ?? el).parentElement; node && node !== document.body; node = node.parentElement) {
                        const style = getComputedStyle(node);
                        if (style.overflowX === 'visible' && style.overflowY === 'visible') continue;
                        const c = node.getBoundingClientRect();
                        if (ringBox.left - reach < c.left - 0.5 || ringBox.right + reach > c.right + 0.5 || ringBox.top - reach < c.top - 0.5 || ringBox.bottom + reach > c.bottom + 0.5) cut = node.className.slice(0, 40);
                    }
                    // Half of it at least, so that a sliver at the edge does not pass.
                    const w = Math.min(box.right, innerWidth) - Math.max(box.left, 0);
                    const h = Math.min(box.bottom, innerHeight) - Math.max(box.top, 0);
                    const inView = w > 0 && h > 0 && w * h >= (box.width * box.height) / 2;
                    return { inView, ok: ringed && inView && !cut, text: `${el.tagName} "${el.getAttribute('aria-label') ?? el.textContent.trim().slice(0, 40)}" ring=${ringed} inView=${inView} cut=${cut}` };
                });
                if (stop.end) { end = stop.end; break; }
                seen.push(stop.text);
                if (!stop.ok) bad.push(stop.text);
            }
            expect(end).toBe('BODY');
            expect(seen.length).toBeGreaterThan(1);
            expect(bad).toEqual([]);
        });
    }

    test('the palette keeps the focus and gives it back', async ({ page }) => {
        await boot(page, '/styleguide/component/gizmo');
        const trigger = page.getByTestId('viewport-trigger');
        await trigger.focus();
        await page.keyboard.press('Control+k');
        const input = page.getByRole('combobox');
        await expect(input).toBeFocused();
        // The line under the input takes the focus colour of the UI contract.
        const [line, focus] = await input.evaluate((el) => {
            const ref = el.parentElement.appendChild(document.createElement('i'));
            ref.style.color = 'var(--ui-focus)';
            const both = [getComputedStyle(el).borderBottomColor, getComputedStyle(ref).color];
            ref.remove();
            return both;
        });
        expect(line).toBe(focus);
        for (const key of ['Tab', 'Tab', 'Shift+Tab']) await page.keyboard.press(key);
        await expect(input).toBeFocused();
        await input.fill('sample');
        await page.keyboard.press('ArrowDown');
        const active = await input.getAttribute('aria-activedescendant');
        await expect(page.locator(`#${active}`)).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('Escape');
        await expect(trigger).toBeFocused();
    });

    test('the palette over an open menu gives the focus to the trigger of the menu', async ({ page }) => {
        await boot(page, '/styleguide/component/gizmo');
        await openWidthMenu(page);
        await expect(page.locator('[role^="menuitem"]:focus')).toHaveCount(1);
        await page.keyboard.press('Control+k');
        await expect(page.getByRole('combobox')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('viewport-trigger')).toBeFocused();
    });

    test('the palette scrolls to the active result and stays shut behind a modal', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 500 });
        await boot(page, '/styleguide/component/gizmo');
        await page.keyboard.press('Control+k');
        await page.getByRole('combobox').fill('e');
        await expect(page.getByRole('option').nth(12)).toBeAttached();
        await page.keyboard.press('ArrowUp');
        await expect(page.getByRole('option').last()).toBeInViewport({ ratio: 1 });
        // The key hints under the list are the end of the panel.
        await expect(page.getByRole('dialog').locator('> div > div').last()).toBeInViewport({ ratio: 1 });
        // An edited query goes back to the first result, and shows it.
        await page.keyboard.type(' ');
        await expect(page.getByRole('option').first()).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByRole('option').first()).toBeInViewport({ ratio: 1 });
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: /problémy|problems/i }).click();
        await expect(page.locator('dialog[open]')).toBeVisible();
        await page.keyboard.press('Control+k');
        await expect(page.getByRole('combobox')).toHaveCount(0);
    });

    test('a pointer at rest over the results does not take the selection from the arrow keys', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 500 });
        await boot(page, '/styleguide/component/gizmo');
        await page.mouse.move(640, 300);
        await page.keyboard.press('Control+k');
        const input = page.getByRole('combobox');
        await input.fill('e');
        await expect(page.getByRole('option').nth(12)).toBeAttached();
        const activeRow = async () => Number((await input.getAttribute('aria-activedescendant')).split('-').pop());
        // The browser tells the page about a scroll under the pointer a little later.
        const settle = () => page.waitForTimeout(150);
        await settle();
        const steps = [];
        for (let i = 0; i < 12; i += 1) {
            await page.keyboard.press('ArrowDown');
            await settle();
            steps.push(await activeRow());
        }
        expect(steps).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]);
        // A real move still picks the row under the pointer.
        const other = page.getByRole('option').nth(10);
        const box = await other.boundingBox();
        await page.mouse.move(box.x + 50, box.y + box.height / 2, { steps: 3 });
        await expect(other).toHaveAttribute('aria-selected', 'true');
    });

    test('a choice in the open sidebar of a phone moves the focus to its toggle', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 800 });
        await boot(page, '/styleguide/component/gizmo');
        await openSidebar(page);
        await page.locator('aside').getByRole('link', { name: /^Multi/ }).press('Enter');
        await expect(page).toHaveURL(/component\/multi$/);
        await expect(page.locator('#sg-sidebar-toggle')).toBeFocused();
    });

    test('a closed sidebar on a narrow screen takes no focus', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 800 });
        await boot(page, '/styleguide/component/gizmo');
        await page.keyboard.press('Tab');
        await expect(page.getByRole('button', { name: /^(Přepnout|Toggle)/ }).first()).toBeFocused();
    });

    test('a link in a variant description opens from the keyboard', async ({ page }) => {
        await page.route('**/styleguide/api/components*', async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace('Tuned for a', "<a href='/styleguide/overview'>Tuned</a> for a");
            await route.fulfill({ response, body });
        // Once: the link loads a new page, and its own request would still be
        // in this handler when the test ends.
        }, { times: 1 });
        await boot(page, '/styleguide/component/multi');
        await page.getByTestId('variant-tile-description').getByRole('link', { name: 'Tuned' }).focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/styleguide\/overview$/);
    });

    test('a variant tile is isolated from the keyboard', async ({ page }) => {
        await boot(page, '/styleguide/component/multi');
        const tile = page.getByTestId('variant-tile').nth(1);
        const button = tile.getByTestId('variant-tile-label');
        await button.focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/variant=dark-bg/);
    });
});
