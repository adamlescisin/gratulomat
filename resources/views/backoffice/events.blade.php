@extends('backoffice.layout')
@section('title', 'Události')
@section('content')
<section class="panel">
  <div class="row" style="justify-content:space-between;align-items:center;gap:16px">
    <p class="muted" style="margin:0">Jako provozovatel otevřete administraci kterékoli události (pozvánky, moderace, videoprezentace). Novou událost bez platby založíte v průvodci – v posledním kroku zaškrtněte <strong>Založit ručně bez platby</strong>.</p>
    <a class="b b--sm" href="{{ route('wizard') }}">+ Nová událost</a>
  </div>
  @include('backoffice.partials.events-table', ['events' => $events, 'storage' => $storage, 'selectable' => true])
  @if ($events->isNotEmpty())
  <form id="ev-bulk" method="post" action="{{ route('backoffice.events.delete') }}" class="row" style="align-items:center;gap:12px;margin-top:16px;flex-wrap:wrap">@csrf @method('DELETE')
    <span class="muted"><strong data-ev-count>0</strong> vybráno</span>
    <input class="inp" name="confirm" placeholder="napište SMAZAT" autocomplete="off" style="max-width:180px" aria-label="Potvrzení smazání">
    <button class="b b--sm b--ghost" data-ev-del disabled>Smazat vybrané události</button>
    <span class="muted">Smaže se vše včetně vzpomínek a médií a nejde to vrátit. Objednávky a doklady zůstanou.</span>
  </form>
  <script>
    (() => {
      const rows = [...document.querySelectorAll('[data-ev-row]')], all = document.querySelector('[data-ev-all]');
      const upd = () => { const n = rows.filter(r => r.checked).length; document.querySelector('[data-ev-count]').textContent = n; document.querySelector('[data-ev-del]').disabled = n === 0; if (all) all.checked = n > 0 && n === rows.length; };
      all?.addEventListener('change', () => { rows.forEach(r => { r.checked = all.checked; }); upd(); });
      rows.forEach(r => r.addEventListener('change', upd));
      document.getElementById('ev-bulk').addEventListener('submit', ev => { const n = rows.filter(r => r.checked).length; if (!confirm('Trvale smazat ' + n + ' událostí včetně všech vzpomínek a médií?')) ev.preventDefault(); });
    })();
  </script>
  @endif
</section>
@endsection
