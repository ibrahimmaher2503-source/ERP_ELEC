@props(['categories', 'selectedId' => null, 'parentId' => null, 'ancestorIds' => null])

@php
    if ($ancestorIds === null) {
        $ancestorIds = [];
        if ($selectedId !== null && (string) $selectedId !== '') {
            $byId = $categories->keyBy(fn ($item) => (string) $item->id);
            $cursor = $byId->get((string) $selectedId);
            $guard = 0;
            while ($cursor && $cursor->parent_id !== null && $guard++ < 30) {
                $pid = (string) $cursor->parent_id;
                $ancestorIds[$pid] = true;
                $cursor = $byId->get($pid);
            }
        }
    }
    $nodes = $categories->where('parent_id', $parentId);
@endphp

<div class="space-y-1">
    @foreach ($nodes as $category)
        @php
            $hasChildren = $categories->contains(fn ($item) => (string) $item->parent_id === (string) $category->id);
            $isSelected = (string) $selectedId === (string) $category->id;
            $initiallyOpen = $isSelected || isset($ancestorIds[(string) $category->id]);
        @endphp
        <div
            wire:key="category-node-{{ $category->id }}"
            @if ($hasChildren)
                x-data="{ open: @js($initiallyOpen) }"
                x-on:category-tree-toggle-all.window="open = $event.detail.open"
            @endif
        >
            <div @class([
                'flex w-full items-center gap-1 rounded-lg px-1.5 py-1 transition-colors',
                'bg-blue-50 font-semibold text-blue-800' => $isSelected,
                'text-slate-600 hover:bg-slate-50' => ! $isSelected,
            ])>
                @if ($hasChildren)
                    <button
                        type="button"
                        @click.stop="open = !open"
                        :aria-expanded="open.toString()"
                        aria-label="طي أو توسيع {{ $category->name }}"
                        class="flex size-6 shrink-0 items-center justify-center rounded-md text-slate-400 transition hover:bg-slate-200/70 hover:text-slate-700"
                    >
                        <flux:icon name="chevron-left" class="size-3.5 transition-transform duration-150" x-bind:class="open ? '-rotate-90' : ''" />
                    </button>
                @else
                    <span class="size-6 shrink-0" aria-hidden="true"></span>
                @endif

                <button
                    type="button"
                    wire:click="$set('categoryFilter', '{{ $category->id }}')"
                    class="flex min-w-0 flex-1 items-center justify-between py-1.5 pe-1.5 text-start text-sm"
                    aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                >
                    <span class="flex min-w-0 items-center gap-2 truncate">
                        <flux:icon :name="$hasChildren ? 'folder' : 'cube'" class="size-4 shrink-0" />
                        <span class="truncate">{{ $category->name }}</span>
                    </span>
                    <span class="ms-2 shrink-0 text-xs">{{ $category->products_count }}</span>
                </button>
            </div>
            @if ($hasChildren)
                <div
                    x-show="open"
                    x-cloak
                    class="ms-4 mt-1 border-s border-slate-200 ps-2"
                >
                    <x-products.category-tree :categories="$categories" :selected-id="$selectedId" :parent-id="$category->id" :ancestor-ids="$ancestorIds" />
                </div>
            @endif
        </div>
    @endforeach
</div>
