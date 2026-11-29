<script setup>
// The mark on a preview whose height follows its viewport: the preview is
// pinned at the surface's designed height (`pinnedPx`, CHROME_VIEWPORT_HEIGHT_PX
// without one) instead of sized to its content, and
// this says so, so a wrong pin gets reported rather than read as a clipped
// component. `label` is the toolbar form, `chip` the grid-tile and compare
// column form, `scaled` the chip sized in `em` for a surface that scales
// (the board's name row). All carry the measured deltas in `title` and
// `aria-label`. A chip shows only an icon, so its `title` carries the label
// text too.
import { computed } from 'vue';
import { useI18nStore } from '../stores/i18n.js';
import { CHROME_VIEWPORT_HEIGHT_PX } from '../lib/previewHeight.js';

const props = defineProps({
    pin: { type: Object, default: null },
    form: { type: String, default: 'label' },
});

const i18n = useI18nStore();

const text = computed(() => i18n.t('preview.viewport_height'));
const detail = computed(() => {
    if (!props.pin) return '';
    // A page is not probed at two viewports: it is shown at its own height and
    // grows there, so it has its own sentence.
    const key = props.pin.kind === 'page' ? 'preview.viewport_height_detail_page' : 'preview.viewport_height_detail';
    return i18n.t(key)
        .replace('{viewport}', String(props.pin.viewportDeltaPx))
        .replace('{content}', String(props.pin.contentDeltaPx))
        .replace('{pinned}', String(props.pin.pinnedPx ?? CHROME_VIEWPORT_HEIGHT_PX));
});
const accessibleName = computed(() => `${text.value}. ${detail.value}`);
const isChip = computed(() => props.form !== 'label');
const sizeClass = computed(() => ({
    label: 'border gap-1 h-ui-control px-2.5 text-xs font-medium',
    chip: 'border gap-1 h-5 px-1.5 text-[11px] font-semibold',
    // Every length in em: the surface's zoom scales the name row, and a
    // fixed pixel border would fade to a hairline at a low zoom.
    scaled: 'h-[1.25em] px-[0.4em] gap-[0.3em] border-[0.1em] self-center',
}[props.form] ?? 'border gap-1 h-5 px-1.5 text-[11px] font-semibold'));
</script>

<template>
    <span v-if="pin"
          :data-testid="isChip ? 'viewport-height-chip' : 'viewport-height-label'"
          role="note"
          :title="isChip ? accessibleName : detail"
          :aria-label="accessibleName"
          class="shrink-0 inline-flex items-center rounded-ui-pill border-ui-control-border text-ui-muted whitespace-nowrap"
          :class="sizeClass">
        <svg aria-hidden="true" focusable="false" :class="form === 'scaled' ? 'size-[0.85em]' : 'size-3'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 3v18M8 7l4-4 4 4M8 17l4 4 4-4"/>
        </svg>
        <span :class="isChip ? 'sr-only' : ''">{{ text }}</span>
    </span>
</template>
