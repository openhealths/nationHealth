import type { ComponentType } from 'react';
import { createRoot } from 'react-dom/client';
import { addTranslations } from './lib/translations';
import { SchedulePage } from './pages/SchedulePage';

const pages: Record<string, ComponentType | undefined> = { SchedulePage };
const mountedElements = new WeakSet<HTMLElement>();

function mount() {
    document.querySelectorAll<HTMLElement>('[data-react-page]').forEach((element) => {
        const Page = pages[element.dataset.reactPage ?? ''];
        if (!Page || mountedElements.has(element)) return;

        mountedElements.add(element);
        addTranslations(JSON.parse(element.dataset.translations ?? '{}'));
        createRoot(element).render(<Page />);
    });
}

mount();
document.addEventListener('livewire:navigated', mount);
