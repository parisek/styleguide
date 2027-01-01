import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import { setActivePinia, createPinia } from 'pinia';
import { ref, provide, defineComponent, h } from 'vue';
import FoundationsView from './FoundationsView.vue';
import { useI18nStore } from '../stores/i18n.js';
import { useUiStore } from '../stores/ui.js';

function mountView(type = 'foundations', options = {}) {
    setActivePinia(createPinia());
    useI18nStore().strings = { nav: { foundations: 'Foundations', icons: 'Icons' } };
    const Host = defineComponent({
        setup() {
            provide('viewport', { type: ref(type), iframeSrc: ref('/styleguide/render/foundations/index') });
            return () => h(FoundationsView);
        },
    });
    return mount(Host, options);
}

describe('FoundationsView', () => {
    it('renders an iframe pointed at the foundations render endpoint', () => {
        const wrapper = mountView();
        expect(wrapper.find('iframe').attributes('src')).toBe('/styleguide/render/foundations/index');
    });

    it('names the frame after the page it shows', () => {
        expect(mountView().find('iframe').attributes('title')).toBe('Foundations');
        expect(mountView('icons').find('iframe').attributes('title')).toBe('Icons');
    });

    it('shows the loading overlay while ui.isPreviewLoading is true, hides it on iframe load', async () => {
        // Styles compute only in an attached document, and without them
        // isVisible() is always true.
        const wrapper = mountView('foundations', { attachTo: document.body });
        const ui = useUiStore();
        ui.isPreviewLoading = true;
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="foundations-loading"]').isVisible()).toBe(true);
        await wrapper.find('iframe').trigger('load');
        expect(ui.isPreviewLoading).toBe(false);
        expect(wrapper.find('[data-testid="foundations-loading"]').isVisible()).toBe(false);
        wrapper.unmount();
    });
});
