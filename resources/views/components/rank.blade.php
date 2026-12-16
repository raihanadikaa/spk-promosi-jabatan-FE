@props(['value', 'recommended' => null])
{{-- Sorotan memakai status rekomendasi yang tersimpan saat ranking dihitung; bila tidak dikirim, pakai jumlah rekomendasi yang berlaku. --}}
@php $top = $recommended ?? $value <= \App\Queries\PromotionData::recommendedCount(); @endphp
<span {{ $attributes->merge(['class' => 'num inline-grid size-7 shrink-0 place-items-center rounded-ctl text-sm font-bold ' . ($top ? 'bg-brand text-white' : 'bg-canvas text-ink-muted')]) }}>{{ $value }}</span>
