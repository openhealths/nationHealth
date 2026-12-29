<div
    data-livewire-background-actions="refreshNotifications markAsRead markAllAsRead"
    x-data="notificationsDropdown({{ auth()->id() }})"
    @open-notifications.window="open = true"
    @click.outside="open = false"
    @keydown.escape.window="open = false"
    class="relative"
>
    <button
        @click="open = ! open"
        :aria-expanded="open"
        type="button"
        aria-label="Notifications"
        class="mr-1 cursor-pointer rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-900 focus:ring-4 focus:ring-gray-300 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-white dark:focus:ring-gray-600"
    >
        <div class="relative rounded-full" data-notification-bell>
            @icon('bell', 'w-6 h-6 origin-top')
            @if ($this->totalUnreadCount > 0)
                <div
                    data-notification-count="{{ $this->totalUnreadCount }}"
                    aria-live="polite"
                    class="absolute -right-2 -bottom-1 inline-flex h-5 w-5 items-center justify-center rounded-full border-2 border-white bg-red-600 text-xs font-bold text-white dark:border-gray-800"
                >{{ $this->totalUnreadCount > 99 ? '99+' : $this->totalUnreadCount }}</div>
            @endif
        </div>
    </button>

    {{-- List of notifications --}}
    <div
        x-show="open"
        x-cloak
        x-transition:enter="transition ease-out duration-[180ms] motion-reduce:transition-none"
        x-transition:enter-start="opacity-0 -translate-y-1 scale-[0.96]"
        x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-[120ms] motion-reduce:transition-none"
        x-transition:leave-start="opacity-100 translate-y-0 scale-100"
        x-transition:leave-end="opacity-0 -translate-y-1 scale-[0.96]"
        class="notification-panel absolute right-0 z-50 mt-2.75 w-80 origin-top-right overflow-hidden rounded-xl bg-white shadow-lg dark:bg-gray-800"
        style="width: 320px; max-width: 320px; min-width: 320px"
    >
        <div class="flex items-center justify-between border-b border-gray-200 p-4 dark:border-gray-700">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('notifications.title') }}</h3>
            <button
                @if ($this->totalUnreadCount === 0) hidden @endif
                x-cloak
                @click="dismiss()"
                :disabled="dismissing"
                type="button"
                class="text-sm text-blue-600 hover:text-blue-800 hover:underline dark:text-blue-400 dark:hover:text-blue-300"
            >
                {{ __('notifications.close_all') }}
            </button>
        </div>

        <div class="space-y-3 p-4">
            @foreach ($notifications as $notification)
                @php
                    $iconType = $this->getNotificationIconType($notification);
                @endphp
                <div
                    wire:key="notification-{{ $notification->id }}"
                    data-notification-id="{{ $notification->id }}"
                    data-notification-status="{{ $iconType }}"
                    class="relative overflow-hidden rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-600 dark:bg-gray-700"
                >
                    <div class="relative flex items-start gap-3">
                        <div class="mt-0.5 shrink-0">
                            @if (in_array($iconType, ['started', 'resumed'], true))
                                @icon('refresh', 'w-5 h-5 text-blue-600')
                            @elseif ($iconType === 'paused')
                                @icon('alert-circle', 'w-5 h-5 text-amber-600 dark:text-amber-400')
                            @elseif ($iconType === 'completed')
                                @icon('check', 'w-5 h-5 text-green-600')
                            @elseif ($iconType === 'failed')
                                @icon('alert', 'w-5 h-5 text-red-600')
                            @else
                                @icon('alert-circle', 'w-5 h-5 text-red-600')
                            @endif
                        </div>

                        <div class="min-w-0 flex-1 overflow-hidden">
                            @if (!empty($notification->data['title']))
                                <h4 class="pr-6 text-sm leading-tight font-semibold text-gray-900 dark:text-white">
                                    {{ $notification->data['title'] }}
                                </h4>
                                @if (!empty($notification->data['message']))
                                    <p class="mt-1 text-xs leading-snug wrap-break-word text-gray-700 dark:text-gray-300">
                                        {{ $notification->data['message'] }}
                                    </p>
                                @endif
                                <small class="mt-2 block text-xs text-gray-400 dark:text-gray-500">
                                    {{ $notification->created_at->diffForHumans() }}
                                </small>
                            @else
                                <p class="pr-6 text-sm leading-tight wrap-break-word text-gray-900 dark:text-white">
                                    {{ $notification->data['message'] ?? '' }}
                                </p>
                                <small class="mt-1 block text-xs text-gray-500 dark:text-gray-400">
                                    {{ $notification->created_at->diffForHumans() }}
                                </small>
                            @endif
                        </div>

                        <button
                            @click="dismiss($el.closest('[data-notification-id]'))"
                            :disabled="dismissing"
                            type="button"
                            class="absolute top-0 right-0 shrink-0 text-gray-400 transition-colors hover:text-gray-600 disabled:cursor-not-allowed disabled:opacity-50 dark:text-gray-500 dark:hover:text-gray-300"
                            aria-label="Закрити"
                        >
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                </div>
            @endforeach

            @if ($notifications->isEmpty())
                <div class="px-4 py-8 text-center text-gray-400 dark:text-gray-500">{{ __('forms.empty') }}</div>
            @endif
        </div>

        {{-- Link to all notifications --}}
        @if ($notifications->count() > 0)
            <a
                href="{{ Route::has('notifications.index') ? route('notifications.index') : '#' }}"
                class="block border-t border-gray-200 px-4.5 py-2.5 text-left text-sm text-blue-600 hover:text-blue-800 hover:underline dark:border-gray-700 dark:text-blue-400 dark:hover:text-blue-300"
            >
                {{ __('notifications.go_to_notifications') }}
            </a>
        @endif
    </div>
</div>
