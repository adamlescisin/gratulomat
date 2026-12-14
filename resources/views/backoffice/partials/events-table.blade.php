<div class="tbl-wrap"><table class="tbl">
  <thead><tr>@if ($selectable ?? false)<th style="width:32px"><input type="checkbox" data-ev-all aria-label="Vybrat všechny události"></th>@endif<th>Událost</th><th>Typ / tarif</th><th>Datum</th><th>Stav</th><th>Hosté</th><th>Vzpomínky</th>@isset($storage)<th>Úložiště</th>@endisset<th></th></tr></thead>
  <tbody>
  @forelse ($events as $e)
    <tr>
      @if ($selectable ?? false)<td><input type="checkbox" name="ids[]" value="{{ $e->id }}" form="ev-bulk" data-ev-row aria-label="Vybrat {{ $e->title }}"></td>@endif
      <td><strong>{{ $e->title }}</strong> @if ($e->is_test)<span class="tag">TEST</span>@endif<br><span class="muted">/{{ $e->slug }}@if ($e->relationLoaded('organizers') && $e->organizers->isNotEmpty()) · {{ $e->organizers->pluck('email')->join(', ') }}@endif</span></td>
      <td>{{ $e->type }}<br><span class="muted">{{ config("gratulomat.plans.{$e->plan}.name", $e->plan) }}</span></td>
      <td>{{ $e->event_date?->timezone('Europe/Prague')->format('j. n. Y') ?? '–' }}</td>
      <td>{{ $e->status }}</td>
      <td>{{ $e->households_count }}</td>
      <td>{{ $e->memories_count }}</td>
      @isset($storage)
        @php($st = $storage['events'][$e->id] ?? null)
        <td style="white-space:nowrap">{{ \App\Support\StorageStats::mb($st['bytes'] ?? 0) }}@if (! empty($st['originals']))<br><span class="muted">z toho originály {{ \App\Support\StorageStats::mb($st['originals']) }}</span>@endif</td>
      @endisset
      <td style="white-space:nowrap"><a class="b b--sm" href="{{ route('backoffice.event', $e) }}">Upravit</a> <a class="b b--sm b--ghost" href="{{ route('organizer.admin', $e) }}">Administrace</a> <a class="b b--sm b--ghost" href="{{ route('event.show', $e) }}" target="_blank">Stránka ↗</a></td>
    </tr>
  @empty
    <tr><td colspan="9" class="muted">Zatím žádné události. Založte ji příkazem <code>gratulomat:event</code>.</td></tr>
  @endforelse
  </tbody>
</table></div>
