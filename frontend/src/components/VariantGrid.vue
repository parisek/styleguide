<script setup>
// Variant grid core (styleguide 2.0): every discovered variant as its own
// preview screen (default fixture first), tiled to fit the canvas. Rendered
// by PreviewPane.vue whenever `viewport.gridActive` is true (has discovered
// variants, no `?variant=` selected -- a deep link to a specific variant
// still gets the classic single, resizable preview).
//
// Two things distinguish this from the original prototype (commit 91c0524):
//   1. The shared viewport preset (the SAME toolbar dropdown that drives the
//      classic single preview) now applies to every tile -- fixed-width/
//      fixed-height presets render each tile's iframe at exactly the
//      preset's logical size, then scale the whole tile down (never up) to
//      fit that tile's own measured cell width. Full stays fluid (100% cell
//      width, auto content height, no scaling) -- see lib/tileGeometry.js
//      for the (unit-tested) pure math.
//   2. A tile-density control, `ui.variantColumns` (persisted): "auto"
//      derives the minmax() column basis from the shared preset itself (a
//      Desktop preset shouldn't cram to Mobile's tile count -- see
//      lib/tileGeometry.js's autoGridColumnBasis()), or an exact column
//      count 1-4. Replaces the earlier rows/grid toggle -- "1" is the exact
//      visual replacement for the old "rows" stacked layout (see the
//      subgrid comment in the template below for why one column needs no
//      special-casing at all).
import { inject, computed, reactive, watch, onBeforeUnmount } from 'vue';
import { useI18nStore } from '../stores/i18n.js';
import { useUiStore } from '../stores/ui.js';
import { computeTileGeometry, autoGridColumnBasis } from '../lib/tileGeometry.js';
import { entryScrolls, observeContentHeight, designedViewportHeight } from '../lib/previewHeight.js';
import { showSource } from '../lib/runtimeConfig.js';
import SourcePanel from './SourcePanel.vue';
import CompareStrip from './CompareStrip.vue';
import ErrorMark from './ErrorMark.vue';
import ViewportHeightMark from './ViewportHeightMark.vue';
import { useRenderErrorsStore } from '../stores/renderErrors.js';
import { useEntryLinks } from '../composables/useEntryLinks.js';

const i18n = useI18nStore();
const errors = useRenderErrorsStore();
const ui = useUiStore();
const viewport = inject('viewport');
const entryLinks = useEntryLinks();

// Per-tile "Code" toggle: shown only when the server allows the source
// (`showSource` in #sg-config). Open state is keyed like the tile itself,
// so it does not carry over to a same-named tile of another entry.
const sourceEnabled = showSource();
const openSources = reactive({});
function toggleSource(tile) {
    openSources[tile.key] = !openSources[tile.key];
}

// Tile list: the implicit default fixture first (no `?variant=` in its
// render URL), then every discovered variant record in the same
// (filename/id) order ComponentParser::discoverVariants() returns them.
//
// Named-only-variants (v1.1.0): a component may ship ONLY
// styleguide.<variant>.twig siblings with no bare styleguide.twig at all —
// every variant is a first-class named entry, there is no implicit
// "Default" to show. ComponentParser reports this via the additive
// `has_default_variant` field (narrower than `has_styleguide`, which also
// goes true from named variants alone — see its doc in
// ComponentParser::normaliseMetadata()). The synthetic Default tile is
// therefore included only when that flag isn't explicitly false — same
// `!== false` default-true convention the `responsive` field already uses,
// so pre-existing catalogue entries/test doubles that predate this field
// keep behaving exactly as before.
const tiles = computed(() => {
    const item = viewport.currentItem.value;
    if (!item) return [];
    const variants = item.variants ?? [];
    const defaultTile = item.has_default_variant !== false
        // `default_variant_title` (1.24.0): the `title:` of styleguide.twig's
        // own front comment; '' (or an older server without the field)
        // keeps the fixed label.
        ? [{ id: null, label: item.default_variant_title || i18n.t('toolbar.variant_default'), description: '' }]
        : [];
    return [
        ...defaultTile,
        ...variants.map((v) => ({ id: v.id, label: v.title, description: v.description || '' })),
    ].map((tile) => ({ ...tile, src: viewport.iframeSrcForVariant(tile.id) }));
});

// Keyed by slug + variant id (not variant id alone) so navigating to a
// DIFFERENT entry that happens to share a variant id/the default tile
// (e.g. two entries both have a "dark-bg" variant) never reuses the
// previous entry's measured height/cell-width bookkeeping below --
// otherwise the new tile would render at the old entry's content height
// for a moment (the exact "problikne" flash PreviewPane.vue's iframe
// keying also fixes) before its own onTileLoad measurement corrects it.
function tileKey(tile) {
    return `${viewport.slug.value}:${tile.id ?? '__default__'}`;
}

// Per-tile auto-height, same technique as PreviewPane.vue's
// fitIframeToContent() (same-origin iframe -> read contentDocument directly,
// keep a ResizeObserver so post-load DOM changes feed back into height) but
// keyed per tile since every grid cell owns an independent iframe/document.
// Stores the RAW (unscaled) measured content height -- lib/tileGeometry.js's
// computeTileGeometry() is what turns this into a scaled wrapper height when
// a fixed-width preset with no canonical height (or Custom width) is active.
// `heights`/`cellWidths` are plain reactive objects (not Maps) so template
// access stays a normal reactive read; the ResizeObserver registries
// themselves don't need to be reactive, so they're bare Maps.
const heights = reactive({});
// Per-tile pin from observeContentHeight(): set while the tile's content
// follows its viewport height, so ViewportHeightMark shows it in the header.
const pins = reactive({});
const heightObservers = new Map();

// A clickable header is a button with its own name, which hides the chip
// inside it from assistive tech, so the name carries the pin too.
function headerLabel(tile) {
    const name = `${i18n.t('toolbar.variant_isolate_prefix')} ${tile.label}`;
    return pins[tile.key] ? `${name} (${i18n.t('preview.viewport_height')})` : name;
}

// Navigating between two variant-having entries keeps VariantGrid mounted
// (gridActive never flips), so onBeforeUnmount alone would leak one
// ResizeObserver per tile of every previously visited entry — the v-for key
// diff removes the old iframes but nothing revisits their Map entries.
// Prune whenever the live tile-key set changes.
watch(() => tiles.value.map((t) => tileKey(t)), (liveKeys) => {
    const live = new Set(liveKeys);
    for (const [key, ro] of heightObservers) {
        if (!live.has(key)) {
            ro.disconnect();
            heightObservers.delete(key);
            delete heights[key];
            delete pins[key];
        }
    }
});

function onTileLoad(tile, event) {
    const iframe = event.target;
    entryLinks.follow(iframe);
    const doc = iframe?.contentDocument;
    if (!doc) return;
    const key = tileKey(tile);
    const previous = heightObservers.get(key);
    if (previous) previous.disconnect();
    heightObservers.set(key, observeContentHeight(doc, (h, info) => {
        heights[key] = h;
        pins[key] = info?.followsViewport
            ? { kind: info.kind, viewportDeltaPx: info.viewportDeltaPx, contentDeltaPx: info.contentDeltaPx, pinnedPx: info.pinnedPx }
            : null;
    }, { pinnedHeight: () => designedViewportHeight(viewport.effective.value) }));
}

// Per-tile cell width -- the measured width of the tile's own content area
// (independent of every other tile, and of the shared preset's logical
// width), fed into computeTileGeometry()'s fit-to-cell zoom. Registered via
// a function `:ref` on the (layout-stable) content-area wrapper, so it keeps
// working across a fluid<->scaled toggle (only the wrapper's CHILDREN swap
// via v-if, not the wrapper itself).
//
// The wrapper itself carries `p-3` in scaled mode (the padding around the
// scaled screen), so its `clientWidth` (padding-box) OVERSTATES the space
// actually available to the scaled wrapper by the padding amount --
// computeTileGeometry() would then fit the zoom to a cellWidth ~24px too
// generous, sizing `wrapperWidth` past the true content-box and clipping
// the transformed iframe's right edge against the wrapper's own
// `overflow: hidden` (invisible in a screenshot when the box also happens
// to flex-shrink back down, but real content past the true content-box
// still gets cropped). `contentBoxWidth()` subtracts the wrapper's own
// (possibly zero, in fluid mode) padding so both the synchronous initial
// read and every subsequent ResizeObserver tick agree on the same
// padding-excluded number -- ResizeObserver's own `contentRect` already
// excludes padding, so this just makes the FIRST read consistent with it.
const cellWidths = reactive({});
const cellObservers = new Map();

function contentBoxWidth(el) {
    const style = getComputedStyle(el);
    const paddingX = parseFloat(style.paddingLeft || '0') + parseFloat(style.paddingRight || '0');
    return Math.max(0, el.clientWidth - paddingX);
}

function registerCell(key, el) {
    const previous = cellObservers.get(key);
    if (previous) { previous.disconnect(); cellObservers.delete(key); }
    if (!el) return;
    cellWidths[key] = contentBoxWidth(el);
    const ro = new ResizeObserver((entries) => {
        for (const entry of entries) cellWidths[key] = entry.contentRect.width;
    });
    ro.observe(el);
    cellObservers.set(key, ro);
}

// Small pre-measure floor (not the visibly over-tall 320px the original
// prototype used) -- shown only until the first onload/ResizeObserver tick
// resolves a real content height for a Full/no-canonical-height tile;
// fixed-height presets never consult this at all (their tile height is the
// scaled preset height, exactly).
const PRE_MEASURE_MIN_HEIGHT = 96;

// One combined per-tile view-model: geometry (lib/tileGeometry.js's pure
// fit-to-cell math), recomputed whenever the shared preset, this tile's
// measured cell width, or its measured content height changes.
const renderTiles = computed(() => tiles.value.map((tile) => {
    const key = tileKey(tile);
    const geometry = computeTileGeometry({
        presetWidth: viewport.effective.value.width,
        presetHeight: viewport.effective.value.height,
        cellWidth: cellWidths[key] ?? 0,
        rawContentHeight: heights[key] ?? null,
        minHeight: PRE_MEASURE_MIN_HEIGHT,
        // `render: chrome` components declare `min-height: 200vh` for
        // scroll-room, so their content height is a function of their viewport
        // height — auto-sizing the tile to it never converges (#116).
        // A pinned tile takes the designed frame of the moment, so a preset to
        // custom-width switch of the same size, which triggers no measure,
        // still takes the new frame.
        scrolls: entryScrolls(viewport.currentItem.value) || !!pins[key],
        pinnedHeight: designedViewportHeight(viewport.effective.value),
    });
    return {
        ...tile,
        key,
        geometry,
        // The Default tile has no isolated single-preview URL of its own to
        // navigate to: gridActive's own activation rule (useViewportPreset.js)
        // is precisely "no `?variant=` selected", so there is no route that
        // shows the default fixture alone in the classic single preview
        // without ALSO satisfying gridActive and landing back on this same
        // grid. Every other tile isolates cleanly to `?variant=<id>`.
        clickable: tile.id !== null,
    };
}));

// Density control (ui.variantColumns): "auto" derives the auto-fit minmax()
// basis from the shared preset (viewport.effective -- already resolves
// orientation/rotation and Custom width, the SAME dimensions every tile's
// own fit-to-cell zoom above already consumes), so Desktop and Mobile
// presets settle on a different per-row tile count on the same canvas
// instead of always packing to one fixed basis. An exact 1-4 sets the
// column count directly, ignoring the preset entirely.
// Compare mode composes with the grid: every tile shows its own strip of
// widths (CompareStrip.vue, lazy iframes). A strip needs the full canvas
// width, so the grid drops to one tile per row and the density control
// stands aside.
const compare = computed(() => viewport.compareActive.value);

const gridTemplateColumns = computed(() => {
    if (compare.value) return 'minmax(0, 1fr)';
    const columns = ui.variantColumns;
    if (columns === 'auto') {
        const basis = autoGridColumnBasis(viewport.effective.value.width);
        return `repeat(auto-fit, minmax(min(${basis}px, 100%), 1fr))`;
    }
    return `repeat(${columns}, minmax(0, 1fr))`;
});

function isolateTile(tile, event) {
    if (!tile.clickable) return;
    // A link in the description opens itself, for the mouse and for Enter.
    if (event.target.closest('a')) return;
    viewport.setVariant(tile.id);
}

// Every tile renders the SAME shared preset at the SAME zoom (uniform cell
// widths, one preset for the whole grid), so a per-tile scale readout in
// each tile's header used to repeat identical information N times. Report
// the representative (first) tile's zoom up to the shared viewport
// composable instead -- ViewportToolbar.vue's single trigger label shows
// the common scale once, in the same "(NN %)" convention the classic
// single preview's own dimensionsLabel already uses. `immediate: true` so
// the toolbar has a value from this component's very first render, not
// just after the first reactive change.
// In compare mode each strip column has its own zoom (shown in its caption),
// so there is no one grid zoom to report.
watch(() => (compare.value ? null : renderTiles.value[0]?.geometry.zoom ?? null), (zoom) => {
    viewport.setGridZoom(zoom);
}, { immediate: true });

onBeforeUnmount(() => {
    heightObservers.forEach((ro) => ro.disconnect());
    heightObservers.clear();
    cellObservers.forEach((ro) => ro.disconnect());
    cellObservers.clear();
    // Never leave a stale grid zoom behind for the classic single preview
    // to inherit -- PreviewPane.vue unmounts this component the instant
    // `gridActive` goes false, so this is the one place that transition is
    // observable from inside the grid itself.
    viewport.setGridZoom(null);
});
</script>

<template>
    <div data-testid="variant-grid" class="w-full p-6">
        <!-- Always a CSS grid, never flex-col -- the density control only
             changes HOW MANY columns `grid-template-columns` describes, not
             whether it's a grid at all. "auto": `auto-fit` +
             `minmax(min(<basis>px, 100%), 1fr)` puts as many tiles side by
             side as fit at >=<basis>px each, then wraps -- a narrow canvas
             (mobile preset width, small window) collapses to a single column
             via the `min(<basis>px, 100%)` clamp instead of overflowing.
             1-4: an exact `repeat(N, minmax(0, 1fr))`, ignoring the preset.
             Every tile spans TWO grid rows (header / canvas) and lays itself
             out with `grid-template-rows: subgrid`, so headers within a ROW
             (not necessarily the whole grid) share the tallest header's
             height in that row, and the canvas row stretches to one uniform
             card height -- this is what N=1 replaces the old "rows" stacked
             layout with: a single-column grid still gives every tile its own
             row (of 2 subgrid tracks), which LOOKS identical to the old
             flex-col stack (nothing to share a row with), so it needed no
             special-casing at all once the rows/grid toggle became a plain
             column count. -->
        <div data-testid="variant-grid-tiles"
             class="grid gap-6"
             :style="{ gridTemplateColumns, gridAutoRows: 'auto' }">
            <!-- Staggered entrance on first render: opacity/translateY tween
                 driven by the .sg-tile-enter keyframe (styleguide.css),
                 30ms further delayed per tile via the --i custom property
                 (index-based, set inline since Tailwind has no per-index
                 arbitrary-value hook). Gated behind
                 prefers-reduced-motion:no-preference in the CSS itself. -->
            <!-- `min-w-0` (here and on the content-area wrapper below): a CSS
                 grid item's automatic minimum width defaults to its content's
                 min-content size, NOT the track it's been sized into --
                 without it, a scaled-DOWN fixed-width preset's iframe (still
                 its full logical width, only visually shrunk via `transform:
                 scale`) forced this card's own column back open to fit it,
                 which then measured back into cellWidths (below) as an even
                 WIDER cell, ratcheting the zoom up to 1 every time -- the
                 documented "scaled down, never up" behavior never actually
                 engaged in a real browser without this. Invisible in jsdom
                 (VariantGrid.spec.js stubs `clientWidth`, never lays
                 anything out for real), only caught via a live Playwright
                 run -- see tests/e2e/playwright/variants.spec.js. -->
            <div v-for="(tile, i) in renderTiles" :key="tile.key"
                 data-testid="variant-tile"
                 class="sg-tile-enter grid grid-rows-[subgrid] row-span-2 gap-y-0 rounded-lg overflow-hidden ring-1 ring-zinc-200 dark:ring-zinc-800 bg-white dark:bg-zinc-900 shadow-sm min-w-0"
                 :style="{ '--i': i }">
                <!-- Slim SPA-chrome header -- variant label (muted) plus an
                     optional description underneath. The shared scale
                     readout lives ONCE in ViewportToolbar.vue's trigger
                     label now, not repeated per tile -- every tile shares
                     the same preset and (uniform cell widths) the same
                     zoom, so a per-tile "375 × 667 · 84 %" was pure
                     redundant noise. `v-html` for the description: same
                     dev-authored-YAML trust model
                     as App.vue's description bar (content originates in the
                     project's own .twig front-comment, never visitor input).
                     Clickable (mouse + keyboard) for every tile EXCEPT the
                     Default one -- see `clickable`'s comment above. -->
                <!-- Header row: the clickable label area, plus the optional
                     "Code" toggle as its sibling -- a button nested inside
                     the role=button header would be two controls in one. -->
                <div class="flex items-start border-b border-zinc-200 dark:border-zinc-800 shrink-0 min-w-0">
                <div data-testid="variant-tile-header"
                     class="px-3 py-2 flex-1 min-w-0 flex items-start gap-2"
                     :class="tile.clickable ? 'cursor-pointer group' : ''"
                     @click="isolateTile(tile, $event)">
                    <!-- The whole header reacts to the mouse, but only the
                         label is the button: the description may hold links
                         and the error mark is a button, and a control inside
                         a control has no reliable name or focus. Its click
                         (Enter and Space too) bubbles to the header. -->
                    <div class="min-w-0 flex-1">
                        <component :is="tile.clickable ? 'button' : 'div'"
                             data-testid="variant-tile-label"
                             :type="tile.clickable ? 'button' : undefined"
                             :aria-label="tile.clickable ? headerLabel(tile) : undefined"
                             class="block text-left text-xs font-semibold uppercase tracking-wide text-ui-muted"
                             :class="tile.clickable ? 'rounded-sm group-hover:text-zinc-900 dark:group-hover:text-zinc-100 group-hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-focus' : ''">{{ tile.label }}</component>
                        <div v-if="tile.description" data-testid="variant-tile-description" class="sg-description-bar mt-0.5 text-xs text-ui-muted leading-relaxed" v-html="tile.description"></div>
                    </div>
                    <!-- JavaScript errors in this tile, at any width. -->
                    <ErrorMark :count="errors.countFor(tile.key)" />
                    <ViewportHeightMark :pin="pins[tile.key] && { ...pins[tile.key], pinnedPx: designedViewportHeight(viewport.effective.value) }" form="chip" />
                    <!-- Expand affordance: a discoverable hint that this
                         header click-throughs to the classic single
                         preview (VariantGrid's own equivalent of a link
                         underline). Muted and hidden by default; surfaced
                         on hover for mouse users AND on focus-visible for
                         keyboard users -- a hover-only reveal would leave a
                         keyboard user tabbed onto a "button" with no visual
                         confirmation it's interactive at all. Never
                         rendered for the Default tile, which isn't
                         clickable in the first place. -->
                    <svg v-if="tile.clickable" data-testid="variant-tile-expand-icon" aria-hidden="true" focusable="false"
                         class="w-3.5 h-3.5 mt-0.5 shrink-0 text-ui-muted opacity-0 transition-opacity group-hover:opacity-100 group-has-focus-visible:opacity-100"
                         viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 3H5a2 2 0 0 0-2 2v4M15 3h4a2 2 0 0 1 2 2v4M9 21H5a2 2 0 0 1-2-2v-4M15 21h4a2 2 0 0 0 2-2v-4"/>
                    </svg>
                </div>
                <button v-if="sourceEnabled" type="button"
                        data-testid="variant-tile-code-toggle"
                        @click="toggleSource(tile)"
                        :aria-pressed="openSources[tile.key] ? 'true' : 'false'"
                        :aria-label="`${i18n.t('source.toggle')}: ${tile.label}`"
                        class="shrink-0 m-1.5 px-2 h-6 rounded text-[11px] font-semibold uppercase tracking-wide transition-colors"
                        :class="openSources[tile.key] ? 'bg-zinc-800 text-white dark:bg-zinc-200 dark:text-zinc-900' : 'text-zinc-500 hover:text-zinc-900 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:text-zinc-100 dark:hover:bg-zinc-800'">{{ i18n.t('source.toggle') }}</button>
                </div>
                <!-- Content-area wrapper: stable across a fluid<->scaled swap
                     (only its CHILDREN toggle via v-if below) so the
                     ResizeObserver registered on it keeps reporting this
                     tile's cell width regardless of which mode is active.
                     `relative` anchors the source overlay; while it is open
                     the cell keeps room for a few lines of code even when
                     the preview itself is short. -->
                <div :ref="(el) => registerCell(tile.key, el)"
                     class="relative bg-zinc-50 dark:bg-zinc-950/40 min-w-0"
                     :class="[compare ? 'p-3' : (tile.geometry.fluid ? '' : 'flex justify-center p-3'), openSources[tile.key] ? 'min-h-64' : '']">
                    <SourcePanel v-if="openSources[tile.key]"
                                 class="absolute inset-0 z-10"
                                 :type="viewport.type.value" :slug="viewport.slug.value" :variant="tile.id" />
                    <CompareStrip v-if="compare"
                                  :tile="tile.key"
                                  :label="tile.label"
                                  :src="tile.src"
                                  :widths="viewport.selectedWidths.value"
                                  :scrolls="entryScrolls(viewport.currentItem.value)" />
                    <!-- Full preset: fluid tile, no scaling -- iframe width
                         tracks the cell via `w-full`, height is content-fit.
                         `:key="tile.src"` remounts the iframe whenever the
                         render URL changes (reload nonce, theme toggle,
                         locale) instead of patching `src` in place -- same
                         flash-free-navigation fix as PreviewPane.vue's
                         single iframe; a patched src keeps painting the OLD
                         document until the new one loads. -->
                    <iframe v-else-if="tile.geometry.fluid"
                            :key="tile.src"
                            :src="tile.src"
                            :data-sg-tile="tile.key"
                            :data-sg-label="tile.label"
                            :title="tile.label"
                            class="w-full border-0 block bg-white"
                            :style="{ height: tile.geometry.iframeHeight + 'px' }"
                            @load="onTileLoad(tile, $event)"></iframe>
                    <!-- Fixed-width preset (device or Custom): iframe renders
                         at the preset's own logical size, then the whole
                         wrapper is scaled down (never up) to fit this tile's
                         cell -- same wrapper/transform-scale pairing as the
                         classic single preview (PreviewPane.vue). -->
                    <div v-else
                         class="overflow-hidden bg-white ring-1 ring-zinc-200 dark:ring-zinc-800 rounded shadow-sm"
                         :style="{ width: tile.geometry.wrapperWidth + 'px', height: tile.geometry.wrapperHeight + 'px' }">
                        <iframe :key="tile.src"
                                :src="tile.src"
                                :data-sg-tile="tile.key"
                                :data-sg-label="tile.label"
                                :title="tile.label"
                                :data-sg-width="tile.geometry.iframeWidth"
                                class="border-0 block"
                                :style="{ width: tile.geometry.iframeWidth + 'px', height: tile.geometry.iframeHeight + 'px', transform: `scale(${tile.geometry.zoom})`, transformOrigin: '0 0' }"
                                @load="onTileLoad(tile, $event)"></iframe>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
