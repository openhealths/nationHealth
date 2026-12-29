import { animateDismissal, animateNotifications, notificationPositions } from './notification-motion';

const channels = new Map();

// Echo leaves the channel for everyone, so keep it until the last watcher closes.
function subscribe(name, listener, bind) {
    if (!window.Echo) return;

    if (!channels.has(name)) {
        const listeners = new Set();
        const state = { listeners, subscribed: false };
        channels.set(name, state);
        const channel = window.Echo.private(name);
        bind(channel, listeners);
        channel.subscribed(() => {
            listeners.forEach(item => item.ready(state.subscribed));
            state.subscribed = true;
        });
    }

    const state = channels.get(name);
    state.listeners.add(listener);
    if (state.subscribed) listener.ready(false);

    return () => {
        state.listeners.delete(listener);
        if (!state.listeners.size) {
            window.Echo.leave(name);
            channels.delete(name);
        }
    };
}

function subscribeToUser(userId, listener) {
    return subscribe(`App.Models.User.${userId}`, listener, (channel, listeners) => {
        channel.notification(({ id }) => listeners.forEach(item => item.notification?.(id)));
        channel.listen('EHealthSubmissionUpdated', ({ submissionId }) => {
            listeners.forEach(item => item.submission?.(submissionId));
        });
    });
}

export function notificationsDropdown(userId) {
    let unsubscribe;
    let refresh;
    const incoming = new Set();

    return {
        open: false,
        dismissing: false,

        init() {
            this.$watch('open', (open) => {
                if (open) this.$wire.refreshNotifications();
            });

            const reload = (id) => {
                if (id) incoming.add(id);
                clearTimeout(refresh);
                refresh = setTimeout(async () => {
                    // A reconnect refreshes storage too, but only pushed IDs should ring the bell.
                    const ids = new Set(incoming);
                    incoming.clear();
                    const root = this.$root;
                    const before = notificationPositions(root);
                    await this.$wire.refreshNotifications();
                    if (root.isConnected && ids.size) animateNotifications(root, before, ids, this.open);
                }, 150);
            };

            unsubscribe = subscribeToUser(userId, {
                notification: reload,
                ready(reconnected) {
                    if (reconnected) reload();
                },
            });
        },

        async dismiss(card = null) {
            if (this.dismissing) return;
            this.dismissing = true;
            const animations = animateDismissal(this.$root, card);
            try {
                await Promise.allSettled(animations.map(animation => animation.finished));
                if (!this.$root.isConnected) return;
                if (card) await this.$wire.markAsRead(card.dataset.notificationId);
                else await this.$wire.markAllAsRead();
            } finally {
                // Restore the card if the request failed and Livewire kept the old markup.
                animations.forEach(animation => animation.cancel());
                this.dismissing = false;
            }
        },

        destroy() {
            clearTimeout(refresh);
            unsubscribe?.();
        },
    };
}

export function submissionUpdates(userId, action) {
    let unsubscribe;
    let refresh;

    return {
        init() {
            const ids = new Set(this.$root.dataset.submissionIds.split(','));
            const check = () => {
                clearTimeout(refresh);
                refresh = setTimeout(() => this.$wire[action](), 150);
            };

            // A worker may finish before the page subscribes or while the socket reconnects.
            unsubscribe = subscribeToUser(userId, {
                ready: check,
                submission(id) {
                    if (ids.has(String(id))) check();
                },
            });
        },

        destroy() {
            clearTimeout(refresh);
            unsubscribe?.();
        },
    };
}

// Remote searches keep their results in the DOM. Only the sync button changes on a status check.
export function remoteSyncButton(retry) {
    let unsubscribe;

    return {
        watching: true,
        disabled: true,
        retry,

        init() {
            const root = this.$wire.$el;
            const update = ({ detail: { disabled, retry, batchIds = [], entities = [] } }) => {
                this.disabled = disabled;
                this.retry = retry;
                this.watching = batchIds.length + entities.length > 0;
                const data = this.$root.querySelector('[data-livewire-background-actions]')?.dataset;
                if (this.watching && data) {
                    if (batchIds.length) data.syncBatches = batchIds.join(',');
                    if (entities.length) data.syncEntities = entities.join(',');
                }
            };
            root.addEventListener('sync-button-updated', update);
            unsubscribe = () => root.removeEventListener('sync-button-updated', update);
        },

        destroy() {
            unsubscribe?.();
        },
    };
}

export function syncStatus(legalEntityId) {
    let unsubscribe;
    let refresh;

    return {
        init() {
            const data = this.$root.dataset;
            const check = () => {
                clearTimeout(refresh);
                refresh = setTimeout(() => this.$wire[data.livewireBackgroundActions](), 150);
            };

            // A fast batch can finish before the status banner subscribes, or during a reconnect.
            unsubscribe = subscribe(`sync.${legalEntityId}`, {
                ready: check,
                entity(id) {
                    if (data.syncEntities?.split(',').includes(id)) check();
                },
                batch(id) {
                    if (data.syncBatches?.split(',').includes(id)) check();
                },
            }, (channel, listeners) => {
                channel.listen('EntitySyncFinished', ({ entity }) => {
                    listeners.forEach(item => item.entity(entity));
                });
                channel.listen('SyncBatchFinished', ({ batchId }) => {
                    listeners.forEach(item => item.batch(batchId));
                });
            });
        },

        destroy() {
            clearTimeout(refresh);
            unsubscribe?.();
        },
    };
}
