import { createRoot } from 'react-dom/client';
import '@ui/styles/index.css';
import SchedulePage from '@ui/pages/SchedulePage';

const pages = { SchedulePage };

function mount() {
    document.querySelectorAll('[data-react-page]').forEach((element) => {
        const Page = pages[element.dataset.reactPage];
        if (!Page || element.reactRoot) return;

        element.reactRoot = createRoot(element);
        element.reactRoot.render(<Page />);
    });
}

mount();
document.addEventListener('livewire:navigated', mount);
