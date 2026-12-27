@props(['questions'])

<flux:accordion>
    @foreach ($questions as $question => $answer)
        <flux:accordion.item>
            <flux:accordion.heading class="group min-h-11 text-lg! font-semibold! text-slate-950! @3xl/page:text-[clamp(1.125rem,1.85vw,1.5rem)]! @5xl/page:min-h-13 [&>svg]:hidden!">
                <span class="flex items-center justify-between gap-4 text-balance">
                    {{ $question }}
                    <flux:icon.plus class="size-6 shrink-0 text-royal transition-transform group-data-open:rotate-45 @5xl/page:size-8" />
                </span>
            </flux:accordion.heading>
            <flux:accordion.content class="text-base! leading-relaxed text-slate-700! @5xl/page:text-xl!">
                {{ $answer }}
            </flux:accordion.content>
        </flux:accordion.item>
    @endforeach
</flux:accordion>
