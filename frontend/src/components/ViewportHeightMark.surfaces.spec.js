// #269: a compare column and a board frame carry the pinned-height mark of
// their own document, as a variant grid tile does (#268). The observer is
// stubbed, so each test decides what a document reports.
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { setActivePinia, createPinia } from 'pinia';
import CompareStrip from './CompareStrip.vue';
import BoardFrame from './BoardFrame.vue';
import { createLoadQueue } from '../lib/loadQueue.js';
import { useI18nStore } from '../stores/i18n.js';
import cs from '../../public/locales/cs.json';

const reports = new Map();
vi.mock('../lib/previewHeight.js', async (importOriginal) => ({
    ...(await importOriginal()),
    observeContentHeight: (doc, onHeight) => {
        const report = reports.get(doc.__width ?? 'board');
        if (report) onHeight(report.h, report.info);
        return { disconnect() {} };
    },
}));

const PIN = { followsViewport: true, kind: 'component', viewportDeltaPx: 800, contentDeltaPx: 320, pinnedPx: 667 };

class FakeIntersectionObserver {
    static instances = [];

    constructor(callback) {
        this.callback = callback;
        this.targets = [];
        FakeIntersectionObserver.instances.push(this);
    }

    observe(el) { this.targets.push(el); }

    disconnect() {}

    fire() { this.callback(this.targets.map((target) => ({ target, isIntersecting: true }))); }
}

beforeEach(() => {
    setActivePinia(createPinia());
    useI18nStore().strings = cs;
    reports.clear();
    FakeIntersectionObserver.instances = [];
    vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

async function loadColumns(wrapper, widths) {
    const frames = wrapper.findAll('iframe');
    for (const [i, width] of widths.entries()) {
        Object.defineProperty(frames[i].element, 'contentDocument', { value: { __width: width } });
        await frames[i].trigger('load');
    }
    await nextTick();
}

describe('compare columns', () => {
    it('mark only the column whose content follows its viewport', async () => {
        reports.set(320, { h: 568, info: { ...PIN, pinnedPx: 568 } });
        reports.set(1440, { h: 400, info: { followsViewport: false } });
        const wrapper = mount(CompareStrip, { props: { src: '/r', widths: [1440, 320] }, attachTo: document.body });
        await loadColumns(wrapper, [1440, 320]);
        const columns = wrapper.findAll('[data-testid="compare-column"]');
        expect(columns[0].find('[data-testid="viewport-height-chip"]').exists()).toBe(false);
        const chip = columns[1].get('[data-testid="viewport-height-chip"]');
        expect(chip.attributes('aria-label')).toMatch(/\+800 px.*\+320 px.*568 px/);
        wrapper.unmount();
    });

    it('drop the mark of a column whose width is unticked or whose document is replaced', async () => {
        reports.set(320, { h: 568, info: PIN });
        reports.set(768, { h: 1024, info: PIN });
        const wrapper = mount(CompareStrip, { props: { src: '/r', widths: [768, 320] }, attachTo: document.body });
        await loadColumns(wrapper, [768, 320]);
        expect(wrapper.findAll('[data-testid="viewport-height-chip"]')).toHaveLength(2);
        await wrapper.setProps({ widths: [768] });
        expect(wrapper.findAll('[data-testid="viewport-height-chip"]')).toHaveLength(1);
        await wrapper.setProps({ src: '/r2' });
        expect(wrapper.findAll('[data-testid="viewport-height-chip"]')).toHaveLength(0);
        wrapper.unmount();
    });
});

describe('board frames', () => {
    async function loadFrame(info, onPin) {
        reports.set('board', { h: 900, info });
        const wrapper = mount(BoardFrame, {
            props: {
                entry: { key: 'page:home', id: 'home', name: 'home' },
                src: '/r', href: '/h', x: 0, y: 0, width: 1440, height: 900, pinnedHeight: 900,
                queue: createLoadQueue(6), onPin,
            },
            attachTo: document.body,
        });
        FakeIntersectionObserver.instances[0].fire();
        await nextTick();
        Object.defineProperty(wrapper.get('iframe').element, 'contentDocument', { value: { addEventListener() {}, removeEventListener() {} } });
        await wrapper.get('iframe').trigger('load');
        return wrapper;
    }

    it('report the pin of a frame whose content follows its viewport', async () => {
        const wrapper = await loadFrame({ ...PIN, kind: 'page', pinnedPx: 900 });
        expect(wrapper.emitted('pin')[0]).toEqual(['page:home', { kind: 'page', viewportDeltaPx: 800, contentDeltaPx: 320, pinnedPx: 900 }]);
        expect(wrapper.emitted('measure')[0]).toEqual(['page:home', 900]);
    });

    it('drop the pin when the document changes or the frame leaves', async () => {
        const onPin = vi.fn();
        const wrapper = await loadFrame({ ...PIN, kind: 'page', pinnedPx: 900 }, onPin);
        expect(onPin).toHaveBeenLastCalledWith('page:home', expect.objectContaining({ pinnedPx: 900 }));
        await wrapper.setProps({ src: '/r2' });
        expect(onPin).toHaveBeenLastCalledWith('page:home', null);
        onPin.mockClear();
        wrapper.unmount();
        expect(onPin).toHaveBeenCalledWith('page:home', null);
    });

    it('report no pin for a frame at its content height', async () => {
        const wrapper = await loadFrame({ followsViewport: false });
        expect(wrapper.emitted('pin')[0]).toEqual(['page:home', null]);
    });
});
