import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

// The measured half of PRODUCT.md, "Accessibility and inclusion": axe-core
// checks the chrome against WCAG 2.x A and AA on every screen, in both
// themes, at the widths of the UI contract. `iframes: false`: the document in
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

test.describe('keyboard walk', () => {
    // Tab from the top, or from the control that opened the menu or drawer, to
    // the first preview frame (its content belongs to the project): every stop
    // is on screen and shows a ring, the browser's own or ours. Not
    // the two modals: the palette holds one stop and has its own test below,
    // and the browser keeps the focus in the list of problems.
    for (const [name, url, act] of SCREENS.filter(([n]) => !['command palette', 'list of problems'].includes(n))) {
        test(`every stop is visible and shows its focus: ${name}`, async ({ page }) => {
            await boot(page, url);
            await act?.(page);
            const bad = [];
            const seen = [];
            let end = 'the limit of the loop';
            for (let i = 0; i < 300; i += 1) {
                await page.keyboard.press('Tab');
                const stop = await page.evaluate(() => {
                    const el = document.activeElement;
                    if (!el || el === document.body || el.tagName === 'IFRAME') return { end: el?.tagName ?? 'none' };
                    const box = el.getBoundingClientRect();
                    // A stretched link draws its ring on the tile around it.
                    const ringed = [el, el.closest('[data-testid="grid-tile"]')].filter(Boolean).some((node) => {
                        const style = getComputedStyle(node);
                        return (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0 && !/^rgba\(.*, 0\)$|^transparent$/.test(style.outlineColor)) || /0px 0px 0px [1-9]/.test(style.boxShadow);
                    });
                    // Half of it at least, so that a sliver at the edge does not pass.
                    const w = Math.min(box.right, innerWidth) - Math.max(box.left, 0);
                    const h = Math.min(box.bottom, innerHeight) - Math.max(box.top, 0);
                    const inView = w > 0 && h > 0 && w * h >= (box.width * box.height) / 2;
                    return { ok: ringed && inView, text: `${el.tagName} "${el.getAttribute('aria-label') ?? el.textContent.trim().slice(0, 40)}" ring=${ringed} inView=${inView}` };
                });
                if (stop.end) { end = stop.end; break; }
                seen.push(stop.text);
                if (!stop.ok) bad.push(stop.text);
            }
            // The walk ends at a preview, or after the last stop of a page without one.
            expect(end).toBe(await page.locator('iframe:not([tabindex="-1"])').count() > 0 ? 'IFRAME' : 'BODY');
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
        });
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
