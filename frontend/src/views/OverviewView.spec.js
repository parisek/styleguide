import { describe, it, expect, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { setActivePinia, createPinia } from 'pinia';
import { createRouter, createMemoryHistory } from 'vue-router';
import OverviewView from './OverviewView.vue';
import { useCatalogStore } from '../stores/catalog.js';
import { useI18nStore } from '../stores/i18n.js';

async function mountOverview() {
    setActivePinia(createPinia());
    localStorage.clear();
    const catalog = useCatalogStore();
    catalog.pages = [{ id: 'homepage', name: 'Homepage', usage: ['hero'], has_styleguide: true }];
    catalog.items = [
        { id: 'hero', name: 'Hero', category: 'Block', has_styleguide: true, figma: 'https://figma/hero' },
        { id: 'gutenberg-block', name: 'GB block', category: 'Gutenberg', has_styleguide: true },
    ];
    useI18nStore().strings = {
        overview: { title: 'Components and pages', subtitle: 'Sub', show_usage: 'Show usage', pages: 'Pages', components: 'Components', used_in: 'Used in' },
        sections: { blocks: 'Blocks', gutenberg: 'Gutenberg', basic: 'Basic' },
    };
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div/>' } }] });
    const wrapper = mount(OverviewView, { global: { plugins: [router] } });
    return { wrapper, router, catalog };
}

describe('OverviewView', () => {
    it('renders the Pages section and both component-category sections with counts', async () => {
        const { wrapper } = await mountOverview();
        expect(wrapper.text()).toContain('Homepage');
        expect(wrapper.text()).toContain('Hero');
        expect(wrapper.text()).toContain('GB block');
    });

    it('lists Pages first, then Blocks, then the other sections, under group_by: kind', async () => {
        const { wrapper, catalog } = await mountOverview();
        catalog.componentsGroupBy = 'kind';
        catalog.items = [
            { id: 'btn', name: 'Button', kind: 'element', has_styleguide: true },
            { id: 'nav', name: 'Nav part', kind: 'part', has_styleguide: true },
            { id: 'hero', name: 'Hero', kind: 'block', has_styleguide: true },
            { id: 'top', name: 'Top', kind: 'section', has_styleguide: true },
        ];
        useI18nStore().strings.sections = { blocks: 'Blocks', sections: 'Sections', basic: 'Basic', parts: 'Parts' };
        await flushPromises();
        const headings = wrapper.findAll('h2').map((h) => h.text());
        expect(headings.slice(0, 3)).toEqual(['Pages', 'Blocks', 'Basic']);
        expect(headings).toEqual(['Pages', 'Blocks', 'Basic', 'Parts', 'Sections']);
    });

    it('with components.sections the configured order is kept, Blocks not moved first', async () => {
        const { wrapper, catalog } = await mountOverview();
        catalog.componentsSections = [{ id: 'eshop', label: 'Shop' }, { id: 'basic' }, { id: 'blocks' }, { id: 'other', fallback: true }];
        catalog.items = [
            { id: 'btn', name: 'Button', section: 'basic', has_styleguide: true },
            { id: 'hero', name: 'Hero', section: 'blocks', has_styleguide: true },
            { id: 'cart', name: 'Cart', section: 'eshop', has_styleguide: true },
        ];
        await flushPromises();
        expect(wrapper.findAll('h2').map((h) => h.text())).toEqual(['Pages', 'Shop', 'Basic', 'Blocks']);
    });

    it('shows a Figma link icon for an item carrying a figma metadata field', async () => {
        const { wrapper } = await mountOverview();
        expect(wrapper.find('a[href="https://figma/hero"]').exists()).toBe(true);
    });

    it('shows forward usage chips under a page when showUsage is on', async () => {
        const { wrapper } = await mountOverview();
        expect(wrapper.text()).toContain('Used in');
        // "Hero" appears both as its own row title and as a forward-usage chip
        // under Homepage; assert the chip specifically renders (button, not link).
        const chipButtons = wrapper.findAll('button').filter((b) => b.text() === 'Hero');
        expect(chipButtons.length).toBeGreaterThan(0);
    });

    it('shows a used component that the catalogue does not have as text, not as a control', async () => {
        const { wrapper, catalog } = await mountOverview();
        catalog.pages = [{ id: 'homepage', name: 'Homepage', usage: ['nowhere'], has_styleguide: true }];
        await flushPromises();
        const row = wrapper.findAll('li').find((li) => /nowhere/i.test(li.text()));
        expect(row.find('span').exists()).toBe(true);
        expect(row.find('button').exists()).toBe(false);
    });

    it('persists the showUsage toggle to sg-overview-show-usage', async () => {
        const { wrapper } = await mountOverview();
        const checkbox = wrapper.find('input[type="checkbox"]');
        await checkbox.setValue(false);
        await wrapper.vm.$nextTick();
        expect(localStorage.getItem('sg-overview-show-usage')).toBe('false');
    });

    it('navigates via router.push when a component row link is clicked', async () => {
        const { wrapper, router } = await mountOverview();
        const heroLink = wrapper.findAll('a').find((a) => a.text() === 'Hero');
        await heroLink.trigger('click');
        // router.push() resolves its navigation guard chain over many
        // microtask ticks — see Sidebar.spec.js for the same documented
        // vue-router + vue-test-utils pattern this mirrors.
        await flushPromises();
        expect(router.currentRoute.value.fullPath).toBe('/component/hero');
    });
});
