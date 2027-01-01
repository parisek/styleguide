import { describe, it, expect, afterEach, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { resetRuntimeConfig } from '../lib/runtimeConfig.js';
import { setActivePinia, createPinia } from 'pinia';
import { ref, provide, defineComponent, h, nextTick } from 'vue';
import { CHROME_VIEWPORT_HEIGHT_PX } from '../lib/previewHeight.js';
import VariantGrid from './VariantGrid.vue';
import { useViewportPreset } from '../composables/useViewportPreset.js';
import { useI18nStore } from '../stores/i18n.js';
import { useCatalogStore } from '../stores/catalog.js';
import { useUiStore } from '../stores/ui.js';
import { useRenderErrorsStore } from '../stores/renderErrors.js';
import { vi } from 'vitest';

function mountGrid(type = 'component', slug = 'multi', { items, variant, setVariant } = {}) {
    // Every mount gets a genuinely fresh ui store -- localStorage.clear()
    // first, otherwise a PREVIOUS test's ui.setWidth() (previewWidth is
    // persisted via usePersistedRef, real localStorage, not reset by
    // setActivePinia(createPinia()) alone) leaks into this test's "default"
    // preset expectations.
    localStorage.clear();
    setActivePinia(createPinia());
    useI18nStore().strings = { toolbar: { variant_default: 'Default', variant_isolate_prefix: 'Isolate' } };
    useCatalogStore().items = items ?? [{
        id: 'multi',
        name: 'Multi',
        variants: [
            { id: 'dark-bg', title: 'dark-bg', description: '' },
            { id: 'secondary', title: 'Secondary style', description: 'Tuned for a secondary-toned surface.' },
        ],
    }];

    let capturedViewport;
    const Host = defineComponent({
        setup() {
            const typeRef = ref(type);
            const slugRef = ref(slug);
            const viewport = useViewportPreset({ type: typeRef, slug: slugRef, variant, setVariant });
            capturedViewport = viewport;
            provide('viewport', viewport);
            return () => h(VariantGrid);
        },
    });
    const wrapper = mount(Host, { attachTo: document.body });
    // Exposed for tests that assert on the composable's own state (e.g.
    // gridZoom reporting) alongside the rendered DOM -- an additive
    // property, so every pre-existing `wrapper.find(...)`/`wrapper.vm`
    // call site above is unaffected.
    wrapper.viewport = capturedViewport;
    return wrapper;
}

// Stubs `clientWidth` (jsdom never computes real layout, so every element's
// clientWidth reads 0) to a fixed value for the lifetime of a test --
// VariantGrid's per-tile ResizeObserver registration reads it synchronously
// off the content-area wrapper at mount time, so this must be installed
// BEFORE calling mountGrid(). Mirrors the codebase's existing pattern of
// swapping in a tracking/stub global for the duration of one test (see
// PreviewPane.spec.js's TrackingResizeObserver swap).
function stubClientWidth(px) {
    const original = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'clientWidth');
    Object.defineProperty(HTMLElement.prototype, 'clientWidth', { configurable: true, value: px });
    return () => {
        if (original) Object.defineProperty(HTMLElement.prototype, 'clientWidth', original);
        else delete HTMLElement.prototype.clientWidth;
    };
}

describe('VariantGrid', () => {
    it('renders one tile for the default fixture plus one per discovered variant, in order', () => {
        const wrapper = mountGrid();
        const tiles = wrapper.findAll('[data-testid="variant-tile"]');
        expect(tiles).toHaveLength(3);
        const labels = tiles.map((t) => t.find('[data-testid="variant-tile-label"]').text());
        expect(labels).toEqual(['Default', 'dark-bg', 'Secondary style']);
    });

    it('labels the default tile with the title of styleguide.twig when the server sends one', () => {
        const wrapper = mountGrid('component', 'multi', {
            items: [{
                id: 'multi',
                name: 'Multi',
                default_variant_title: 'Layout 238',
                variants: [{ id: 'dark-bg', title: 'dark-bg', description: '' }],
            }],
        });
        const labels = wrapper.findAll('[data-testid="variant-tile-label"]').map((l) => l.text());
        expect(labels).toEqual(['Layout 238', 'dark-bg']);
    });

    it('keeps the "Default" label when the title is empty', () => {
        const wrapper = mountGrid('component', 'multi', {
            items: [{ id: 'multi', name: 'Multi', default_variant_title: '', variants: [{ id: 'a', title: 'A', description: '' }] }],
        });
        expect(wrapper.find('[data-testid="variant-tile-label"]').text()).toBe('Default');
    });

    it('renders the description only for variants that have one', () => {
        const wrapper = mountGrid();
        const tiles = wrapper.findAll('[data-testid="variant-tile"]');
        expect(tiles[0].find('[data-testid="variant-tile-description"]').exists()).toBe(false); // Default
        expect(tiles[1].find('[data-testid="variant-tile-description"]').exists()).toBe(false); // dark-bg
        expect(tiles[2].find('[data-testid="variant-tile-description"]').text()).toBe('Tuned for a secondary-toned surface.');
    });

    it('gives each tile an iframe src isolating its own variant, default tile carrying no ?variant=', () => {
        const wrapper = mountGrid();
        const srcs = wrapper.findAll('[data-testid="variant-tile"] iframe').map((f) => f.attributes('src'));
        expect(srcs).toEqual([
            '/styleguide/render/component/multi',
            '/styleguide/render/component/multi?variant=dark-bg',
            '/styleguide/render/component/multi?variant=secondary',
        ]);
    });

    // VariantGrid itself always renders a "Default" tile for whatever
    // catalogue entry it's pointed at -- deciding whether to mount it at
    // all when an entry has no variants is PreviewPane.vue's job (see
    // useViewportPreset.js's `gridActive` and PreviewPane.spec.js's "grid
    // mode" tests), not this component's. This item omits `has_default_variant`
    // entirely (pre-v1.1.0 shape) -- the `!== false` check treats that the
    // same as an explicit `true`, so BC holds without touching this fixture.
    it('still renders a single Default tile for a variant-less entry (caller decides whether to mount the grid at all)', () => {
        const wrapper = mountGrid('component', 'hero', { items: [{ id: 'hero', name: 'Hero' }] });
        const tiles = wrapper.findAll('[data-testid="variant-tile"]');
        expect(tiles).toHaveLength(1);
        expect(tiles[0].find('[data-testid="variant-tile-label"]').text()).toBe('Default');
    });

    it('renders only the named variant tiles when has_default_variant is false -- no synthetic Default tile', () => {
        const wrapper = mountGrid('component', 'only-variants', {
            items: [{
                id: 'only-variants',
                name: 'Only Variants',
                has_default_variant: false,
                variants: [
                    { id: 'first', title: 'First', description: '' },
                    { id: 'second', title: 'Second', description: 'Second named variant.' },
                ],
            }],
        });
        const tiles = wrapper.findAll('[data-testid="variant-tile"]');
        expect(tiles).toHaveLength(2);
        const labels = tiles.map((t) => t.find('[data-testid="variant-tile-label"]').text());
        expect(labels).toEqual(['First', 'Second']);

        // No synthetic default tile ahead of it -- the FIRST tile here is
        // itself a real, clickable/isolatable variant (unlike the Default
        // tile's own header, which is never clickable).
        expect(tiles[0].find('[data-testid="variant-tile-label"]').element.tagName).toBe('BUTTON');
    });

    it('keeps rendering the Default tile first when has_default_variant is explicitly true', () => {
        const wrapper = mountGrid('component', 'only-variants', {
            items: [{
                id: 'only-variants',
                name: 'Only Variants',
                has_default_variant: true,
                variants: [{ id: 'first', title: 'First', description: '' }],
            }],
        });
        const tiles = wrapper.findAll('[data-testid="variant-tile"]');
        expect(tiles).toHaveLength(2);
        expect(tiles[0].find('[data-testid="variant-tile-label"]').text()).toBe('Default');
        expect(tiles[1].find('[data-testid="variant-tile-label"]').text()).toBe('First');
    });

    it('applies the (small, non-over-tall) pre-measure fallback height before any iframe has loaded', () => {
        const wrapper = mountGrid();
        const heights = wrapper.findAll('[data-testid="variant-tile"] iframe').map((f) => f.attributes('style'));
        expect(heights.every((style) => style.includes('height: 96px'))).toBe(true);
    });

    // jsdom never actually navigates a same-origin iframe to its `src` (no
    // real network stack), so `contentDocument` exists but
    // `contentDocument.documentElement` stays null -- onTileLoad()'s
    // `doc.documentElement?.scrollHeight` optional-chaining must tolerate
    // that instead of throwing, same as PreviewPane.vue's fitIframeToContent().
    it('does not throw when the load event fires against a not-yet-navigated iframe document', async () => {
        const wrapper = mountGrid();
        const iframe = wrapper.findAll('[data-testid="variant-tile"] iframe')[0];
        await expect(iframe.trigger('load')).resolves.not.toThrow();
        expect(iframe.attributes('style')).toContain('height: 96px');
    });
});

// Device presets in the variant grid (styleguide 2.0): the shared toolbar
// viewport preset (same one that drives the classic single preview) applies
// uniformly to every tile, scaled down per tile to fit that tile's own
// measured cell width -- see lib/tileGeometry.js for the underlying math
// (unit-tested there directly; these specs cover the Vue-level wiring).
describe('VariantGrid — device presets', () => {
    it('renders the Full preset (default) as fluid tiles -- no scaling, no per-tile scale readout', () => {
        const wrapper = mountGrid();
        const iframe = wrapper.findAll('[data-testid="variant-tile"] iframe')[0];
        expect(iframe.classes()).toContain('w-full');
        expect(iframe.attributes('style')).not.toContain('transform');
        expect(wrapper.find('[data-testid="variant-tile-scale"]').exists()).toBe(false);
    });

    // The per-tile "375 × 667 · 53 %" readout is gone (styleguide 2.0 UX
    // fix) -- every tile shares the identical preset and, since cell
    // widths are uniform, the identical zoom, so it was pure repeated
    // noise. VariantGrid.vue now reports just the representative (first)
    // tile's zoom up to the shared viewport composable instead, for
    // ViewportToolbar.vue's single trigger label to show once (see
    // ViewportToolbar.spec.js).
    it('scales a fixed-width/fixed-height preset down to fit each tile\'s measured cell width, with no per-tile readout -- reports the shared zoom to the viewport composable instead', async () => {
        const restore = stubClientWidth(200);
        try {
            const wrapper = mountGrid();
            const ui = useUiStore();
            ui.setWidth('375px', 667);
            await wrapper.vm.$nextTick();

            const tile = wrapper.findAll('[data-testid="variant-tile"]')[0];
            const iframe = tile.find('iframe');
            const expectedZoom = 200 / 375;
            expect(iframe.attributes('style')).toContain('width: 375px');
            expect(iframe.attributes('style')).toContain('height: 667px');
            const scale = iframe.attributes('style').match(/transform: scale\(([\d.]+)\)/);
            expect(Number(scale?.[1])).toBeCloseTo(expectedZoom, 5);

            expect(wrapper.find('[data-testid="variant-tile-scale"]').exists()).toBe(false);
            expect(wrapper.viewport.gridZoom.value).toBeCloseTo(expectedZoom, 10);
        } finally {
            restore();
        }
    });

    it('never upscales a tile beyond the preset\'s logical size when the cell is wider than the preset, and reports a zoom of 1', async () => {
        const restore = stubClientWidth(2000);
        try {
            const wrapper = mountGrid();
            const ui = useUiStore();
            ui.setWidth('375px', 667);
            await wrapper.vm.$nextTick();

            const iframe = wrapper.findAll('[data-testid="variant-tile"] iframe')[0];
            expect(iframe.attributes('style')).toContain('transform: scale(1)');
            expect(wrapper.viewport.gridZoom.value).toBe(1);
        } finally {
            restore();
        }
    });

    it('resets the shared grid zoom to null on unmount so the classic single preview is never left with a stale value', async () => {
        const restore = stubClientWidth(200);
        try {
            const wrapper = mountGrid();
            const ui = useUiStore();
            ui.setWidth('375px', 667);
            await wrapper.vm.$nextTick();
            expect(wrapper.viewport.gridZoom.value).not.toBeNull();

            wrapper.unmount();
            expect(wrapper.viewport.gridZoom.value).toBeNull();
        } finally {
            restore();
        }
    });
});

describe('VariantGrid — density control (ui.variantColumns)', () => {
    it('defaults to Auto -- CSS grid, auto-fit columns, always the 420px fluid basis at the Full preset', () => {
        const wrapper = mountGrid();
        const container = wrapper.find('[data-testid="variant-grid-tiles"]');
        expect(container.classes()).toContain('grid');
        expect(container.attributes('style')).toContain('grid-template-columns: repeat(auto-fit, minmax(min(420px, 100%), 1fr))');
    });

    it('Auto derives a larger basis from a device preset (preset width + tile chrome padding)', async () => {
        const wrapper = mountGrid();
        const ui = useUiStore();
        ui.setWidth('1280px', 800);
        await wrapper.vm.$nextTick();
        const container = wrapper.find('[data-testid="variant-grid-tiles"]');
        expect(container.attributes('style')).toContain('minmax(min(1312px, 100%), 1fr)');
    });

    it('stays a CSS grid (never flex-col) at every density -- 1-4 use an exact repeat(N, ...) column count', async () => {
        const wrapper = mountGrid();
        const ui = useUiStore();
        for (const n of [1, 2, 3, 4]) {
            ui.setVariantColumns(n);
            // eslint-disable-next-line no-await-in-loop -- each iteration needs its
            // own re-render before asserting the freshly computed style string.
            await wrapper.vm.$nextTick();
            const container = wrapper.find('[data-testid="variant-grid-tiles"]');
            expect(container.classes()).toContain('grid');
            expect(container.classes()).not.toContain('flex-col');
            expect(container.attributes('style')).toMatch(new RegExp(`grid-template-columns: repeat\\(${n}, minmax\\(0(px)?, 1fr\\)\\)`));
        }
    });

    it('every tile keeps the subgrid row-span-2 mechanics regardless of density, including N=1 (the old flex-col "rows" branch is gone)', async () => {
        const wrapper = mountGrid();
        const ui = useUiStore();
        ui.setVariantColumns(1);
        await wrapper.vm.$nextTick();
        const tile = wrapper.findAll('[data-testid="variant-tile"]')[0];
        expect(tile.classes()).toContain('grid');
        expect(tile.classes()).toContain('row-span-2');
        expect(tile.classes()).not.toContain('flex-col');
    });
});

describe('VariantGrid — click-to-isolate', () => {
    it('does not make the Default tile header clickable/keyboard-focusable', () => {
        const wrapper = mountGrid();
        const header = wrapper.findAll('[data-testid="variant-tile-header"]')[0];
        expect(header.find('button').exists()).toBe(false);
        expect(header.classes()).not.toContain('cursor-pointer');
    });

    it('makes a variant tile header clickable and calls viewport.setVariant with its id', async () => {
        let capturedId = 'not-called';
        const wrapper = mountGrid('component', 'multi', { setVariant: (id) => { capturedId = id; } });
        const header = wrapper.findAll('[data-testid="variant-tile-header"]')[1]; // dark-bg
        await header.trigger('click');
        expect(capturedId).toBe('dark-bg');
    });

    describe('code toggle', () => {
        function withSourceEnabled(enabled) {
            resetRuntimeConfig();
            document.getElementById('sg-config')?.remove();
            const el = document.createElement('script');
            el.id = 'sg-config';
            el.type = 'application/json';
            el.textContent = JSON.stringify({ baseUrl: '/styleguide', ...(enabled ? { showSource: true } : {}) });
            document.body.appendChild(el);
        }

        afterEach(() => {
            document.getElementById('sg-config')?.remove();
            resetRuntimeConfig();
            vi.unstubAllGlobals();
        });

        it('is absent when the server does not allow the source', () => {
            withSourceEnabled(false);
            const wrapper = mountGrid();
            expect(wrapper.find('[data-testid="variant-tile-code-toggle"]').exists()).toBe(false);
            wrapper.unmount();
        });

        it('opens the source of that one tile without isolating it', async () => {
            withSourceEnabled(true);
            const fetchMock = vi.fn(() => Promise.resolve({
                ok: true, status: 200, json: () => Promise.resolve({ file: 'x', source: '<b>dark</b>' }),
            }));
            vi.stubGlobal('fetch', fetchMock);
            let capturedId = 'not-called';
            const wrapper = mountGrid('component', 'multi', { setVariant: (id) => { capturedId = id; } });
            const tiles = wrapper.findAll('[data-testid="variant-tile"]');
            expect(tiles.map((t) => t.find('[data-testid="variant-tile-code-toggle"]').exists())).toEqual([true, true, true]);

            const toggle = tiles[1].get('[data-testid="variant-tile-code-toggle"]');
            expect(toggle.attributes('aria-pressed')).toBe('false');
            await toggle.trigger('click');
            await flushPromises();

            expect(capturedId).toBe('not-called');
            expect(toggle.attributes('aria-pressed')).toBe('true');
            expect(tiles[1].find('[data-testid="source-panel"]').exists()).toBe(true);
            expect(tiles[0].find('[data-testid="source-panel"]').exists()).toBe(false);
            expect(fetchMock).toHaveBeenCalledWith('/styleguide/api/source/component/multi?variant=dark-bg');

            await toggle.trigger('click');
            expect(tiles[1].find('[data-testid="source-panel"]').exists()).toBe(false);
            wrapper.unmount();
        });
    });

    // Enter and Space on a native button arrive as a click, which bubbles to
    // the header. The header itself is no control: its description may hold
    // links, and a control inside a control has no reliable name or focus.
    it('isolates a variant through its label button', async () => {
        let capturedId = 'not-called';
        const wrapper = mountGrid('component', 'multi', { setVariant: (id) => { capturedId = id; } });
        const header = wrapper.findAll('[data-testid="variant-tile-header"]')[2]; // secondary
        expect(header.attributes('role')).toBeUndefined();
        const button = header.find('button[data-testid="variant-tile-label"]');
        expect(button.attributes('aria-label')).toContain(button.text());
        await button.trigger('click');
        expect(capturedId).toBe('secondary');
    });

    it('leaves a click on a link of the description to the link', async () => {
        let capturedId = 'not-called';
        const wrapper = mountGrid('component', 'only-variants', {
            setVariant: (id) => { capturedId = id; },
            items: [{
                id: 'only-variants',
                name: 'Only Variants',
                has_default_variant: false,
                variants: [{ id: 'first', title: 'First', description: 'See <a href="#docs"><b>docs</b></a>' }],
            }],
        });
        await wrapper.find('[data-testid="variant-tile-description"] b').trigger('click');
        expect(capturedId).toBe('not-called');
        await wrapper.find('[data-testid="variant-tile-description"]').trigger('click');
        expect(capturedId).toBe('first');
    });

    // Discoverability hint for the click-through (styleguide 2.0 UX fix):
    // a subtle expand icon at the right edge of every CLICKABLE tile header,
    // absent entirely from the Default tile's header since it isn't
    // clickable in the first place -- mirrors the role/tabindex split
    // asserted above.
    it('renders the expand icon only on clickable (non-Default) tile headers', () => {
        const wrapper = mountGrid();
        const headers = wrapper.findAll('[data-testid="variant-tile-header"]');
        expect(headers[0].find('[data-testid="variant-tile-expand-icon"]').exists()).toBe(false); // Default
        expect(headers[1].find('[data-testid="variant-tile-expand-icon"]').exists()).toBe(true); // dark-bg
        expect(headers[2].find('[data-testid="variant-tile-expand-icon"]').exists()).toBe(true); // secondary
    });

    it('keeps the expand icon muted/hidden by default, revealed on hover and on keyboard focus', () => {
        const wrapper = mountGrid();
        const icon = wrapper.findAll('[data-testid="variant-tile-header"]')[1].find('[data-testid="variant-tile-expand-icon"]');
        expect(icon.classes()).toContain('opacity-0');
        expect(icon.classes()).toContain('group-hover:opacity-100');
        expect(icon.classes()).toContain('group-has-focus-visible:opacity-100');
    });
});

// Wiring regression for #116. The pure-geometry tests in
// lib/previewHeight.spec.js pin the RULE; this pins that VariantGrid actually
// applies it. Without this, the suite would stay green even if the component
// never passed `scrolls` at all — which is precisely how the first fix shipped
// incomplete.
describe('VariantGrid -- chrome entries do not size to their own content (#116)', () => {
    const chromeItem = [{
        id: 'multi', name: 'Multi', render: 'chrome',
        variants: [{ id: 'fixed', title: 'fixed', description: '' }],
    }];

    it('pins every tile of a chrome entry instead of following a runaway measurement', async () => {
        const wrapper = mountGrid('component', 'multi', { items: chromeItem });
        await nextTick();
        const iframes = wrapper.findAll('iframe');
        expect(iframes.length).toBeGreaterThan(0);
        for (const f of iframes) {
            expect(f.attributes('style')).toContain(`height: ${CHROME_VIEWPORT_HEIGHT_PX}px`);
        }
        wrapper.unmount();
    });

    it('leaves a non-chrome entry measuring its own content', async () => {
        const wrapper = mountGrid('component', 'multi', {
            items: [{ ...chromeItem[0], render: 'inset' }],
        });
        await nextTick();
        for (const f of wrapper.findAll('iframe')) {
            expect(f.attributes('style')).not.toContain(`height: ${CHROME_VIEWPORT_HEIGHT_PX}px`);
        }
        wrapper.unmount();
    });
});

describe('VariantGrid — JavaScript error marks', () => {
    it('stamps each tile iframe and marks a tile header that reported errors, without isolating it', async () => {
        const setVariant = vi.fn();
        const wrapper = mountGrid('component', 'multi', { setVariant });
        const tiles = wrapper.findAll('[data-testid="variant-tile"]');
        const frame = tiles[2].find('iframe');
        expect(frame.attributes('data-sg-label')).toBe('Secondary style');
        const key = frame.attributes('data-sg-tile');
        expect(key).toBeTruthy();

        useRenderErrorsStore().entries = [{ id: 1, frame: frame.element, tile: key, label: 'Secondary style', width: null, kind: 'error', message: 'x', source: '', line: 0 }];
        await wrapper.vm.$nextTick();
        const mark = tiles[2].get('[data-testid="error-mark"]');
        expect(tiles[0].find('[data-testid="error-mark"]').exists()).toBe(false);

        const before = useRenderErrorsStore().openRequest;
        await mark.trigger('click');
        expect(useRenderErrorsStore().openRequest).toBe(before + 1);
        expect(setVariant).not.toHaveBeenCalled();
        wrapper.unmount();
    });
});
