const cards = root => [...root.querySelectorAll('[data-notification-id]')];
const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

export function notificationPositions(root) {
    return new Map(cards(root).map(card => [card.dataset.notificationId, card.offsetTop]));
}

export function animateNotifications(root, before, ids, open) {
    if (reducedMotion()) return;

    const visible = cards(root);
    const arrivals = visible.filter(({ dataset }) => ids.has(dataset.notificationId) && !before.has(dataset.notificationId));
    if (!arrivals.length) return;

    const bell = root.querySelector('[data-notification-bell]');
    bell.querySelector('svg').animate({
        transform: [0, 12, -10, 6, -4, 0].map(angle => `rotate(${angle}deg)`),
    }, { duration: 600, easing: 'ease-in-out' });
    bell.animate({
        boxShadow: ['0 0 0 0 rgb(59 130 246 / 30%)', '0 0 0 10px rgb(59 130 246 / 0%)'],
    }, { duration: 800, easing: 'ease-out' });
    root.querySelector('[data-notification-count]')?.animate({
        transform: [before.size ? 'scale(1)' : 'scale(0)', 'scale(1.25)', 'scale(1)'],
    }, { duration: 300, easing: 'ease-out' });

    if (!open) return;

    // Livewire has already moved the keyed cards. Slide them from their previous positions.
    for (const card of visible) {
        const top = before.get(card.dataset.notificationId);
        if (top !== undefined && top !== card.offsetTop) {
            card.animate({ transform: [`translateY(${top - card.offsetTop}px)`, 'translateY(0)'] }, {
                duration: 250, easing: 'ease-out',
            });
        }
    }
    arrivals.forEach(animateCard);
}

function animateCard(card) {
    card.animate({ opacity: [0, 1], transform: ['translateY(-8px)', 'translateY(0)'] }, {
        duration: 250, easing: 'ease-out',
    });
    const status = card.dataset.notificationStatus;
    const tint = status === 'paused' ? '245 158 11' : '59 130 246';
    card.animate({
        boxShadow: [`inset 0 0 0 200px rgb(${tint} / 16%)`, `inset 0 0 0 200px rgb(${tint} / 0%)`],
    }, { duration: status === 'paused' ? 500 : 2000, easing: 'ease-out' });

    const icon = card.querySelector('svg');
    if (status === 'started' || status === 'resumed') {
        icon.animate({ transform: ['rotate(0)', 'rotate(360deg)'] }, { duration: 700, easing: 'ease-in-out' });
    } else if (status === 'completed') {
        const path = icon.querySelector('path');
        const length = path.getTotalLength();
        path.animate({ strokeDasharray: [length, length], strokeDashoffset: [length, 0] }, 400);
    } else if (status === 'failed') {
        icon.animate({ transform: [0, -2, 2, -1, 1, 0].map(x => `translateX(${x}px)`) }, 350);
    }
}

export function animateDismissal(root, card) {
    if (reducedMotion()) return [];

    const options = { duration: 200, easing: 'ease-in', fill: 'forwards' };
    const animations = (card ? [card] : cards(root)).map(item => item.animate({
        height: [`${item.offsetHeight}px`, '0px'],
        paddingBlock: [getComputedStyle(item).paddingBlockStart, '0px'],
        marginBlockEnd: [getComputedStyle(item).marginBlockEnd, '0px'],
        borderWidth: ['1px', '0px'],
        opacity: [1, 0, 0],
    }, options));
    const badge = root.querySelector('[data-notification-count]');
    if (badge && (!card || badge.dataset.notificationCount === '1')) {
        animations.push(badge.animate({ opacity: [1, 0], transform: ['scale(1)', 'scale(0)'] }, options));
    }
    return animations;
}
