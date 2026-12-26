@extends('teachers._layout', ['nav' => 'tasks._nav'])
@section('title', 'لوحة المهام - ' . ($board ? $branches->firstWhere('id', $board)?->name : 'الإدارة العامة'))

@push('head')
<style>
    .board { display: grid; grid-template-columns: repeat(4, minmax(220px, 1fr)); gap: 12px; overflow-x: auto; align-items: start; }
    .col { background: #f1f4f8; border: 1px solid #e3e8ef; border-radius: 12px; padding: 10px; min-height: 160px; }
    .col.over { outline: 2px dashed var(--primary-dark); outline-offset: -2px; }
    .col h2 { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 8px; }
    .task { background: #fff; border: 1px solid #dbe1ea; border-radius: 8px; padding: 10px; margin-bottom: 8px; }
    .task[draggable=true] { cursor: grab; }
    .task h3 { overflow-wrap: anywhere; }
    .task p { margin: 0 0 6px; white-space: pre-line; overflow-wrap: anywhere; font-size: 13px; color: #4b5565; }
    .task .meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 12.5px; color: #4b5565; }
    .task .row-actions { margin-top: 8px; align-items: center; }
    .task select { width: auto; font-size: 13px; padding: 3px 8px; }
    @media (max-width: 900px) { .board { grid-template-columns: 1fr; } .col { min-height: 0; } }
</style>
@endpush

@section('content')
<div x-data="taskBoard(@js($cards), @js(csrf_token()))">
    @include('books._messages')
    <div class="msg err" role="alert" x-show="failed" x-cloak x-text="failed"></div>
    <div class="card filters">
        @if (auth()->user()->hasGlobalAccessScope())
            <form method="get">
                <label>اللوحة
                    <select name="branch_id" onchange="this.form.submit()">
                        <option value="">الإدارة العامة</option>
                        @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $board)>{{ $item->name }}</option>@endforeach
                    </select>
                </label>
            </form>
        @endif
        <label class="check"><input type="checkbox" x-model="mine"> مهامي فقط</label>
        @if ($manage)<button type="button" class="btn" @click="edit({ id: null, title: '', details: '', due_date: '', assignee_id: '', urgent: false, locked: false })">إضافة مهمة</button>@endif
    </div>

    <div class="board">
        @foreach (\App\Models\StaffTask::COLUMNS as $key => $label)
            <section class="col" data-column="{{ $key }}" aria-label="{{ $label }}" :class="over === '{{ $key }}' && 'over'"
                     @dragover="if (dragged && dragged.targets.includes('{{ $key }}')) { $event.preventDefault(); over = '{{ $key }}'; }"
                     @dragleave="if (!$el.contains($event.relatedTarget)) { over = ''; }" @drop.prevent="over = ''; if (dragged) { move(dragged, '{{ $key }}'); }">
                <h2>{{ $label }} <span class="small" x-text="inColumn('{{ $key }}').length"></span></h2>
                <template x-for="card in inColumn('{{ $key }}')" :key="card.id">
                    <article class="task" :data-task="card.id" :draggable="card.targets.length > 0" @dragstart="dragged = card; $event.dataTransfer.effectAllowed = 'move'; $event.dataTransfer.setData('text/plain', card.title)" @dragend="dragged = null; over = ''">
                        <h3 x-text="card.title"></h3>
                        <p x-show="card.details" x-text="card.details"></p>
                        <div class="meta">
                            <span class="tag bad" x-show="card.urgent">عاجلة</span>
                            <span class="tag info" x-show="card.from_hq && @js($board !== null)">من الإدارة العامة</span>
                            <span x-text="card.assignee || 'لم تُسند'"></span>
                            <span class="tag" :class="card.late && 'bad'" x-show="card.due_date"><span x-text="card.late ? 'متأخرة: ' : 'الموعد: '"></span><span class="ltr" x-text="card.due_date"></span></span>
                        </div>
                        <div class="row-actions" x-show="card.targets.length">
                            <select :aria-label="'نقل ' + card.title" @change="move(card, $event.target.value); $event.target.value = ''">
                                <option value="">نقل إلى</option>
                                @foreach (\App\Models\StaffTask::COLUMNS as $to => $toLabel)<option value="{{ $to }}" x-show="card.targets.includes('{{ $to }}') && card.status !== '{{ $to }}'" :disabled="!card.targets.includes('{{ $to }}') || card.status === '{{ $to }}'">{{ $toLabel }}</option>@endforeach
                            </select>
                            @if ($manage)<button type="button" class="btn sec sm" @click="edit(card)" :aria-label="'تعديل ' + card.title">تعديل</button>@endif
                        </div>
                    </article>
                </template>
                <p class="small" x-show="!inColumn('{{ $key }}').length">لا توجد مهام.</p>
                @if ($key === 'DONE')<p class="small">@if ($all) كل المهام المنجزة. @else المنجزة في آخر {{ $days }} يوماً. <a href="/tasks?all=1{{ $board && auth()->user()->hasGlobalAccessScope() ? '&branch_id=' . $board : '' }}">عرض الكل</a>@endif</p>@endif
            </section>
        @endforeach
    </div>

    @if ($manage)
        <dialog x-ref="form" aria-labelledby="task-form-title">
            <h2 id="task-form-title" x-text="task.id ? 'تعديل مهمة' : 'إضافة مهمة'"></h2>
            <p class="small" x-show="task.locked">هذه مهمة من الإدارة العامة: يختار الفرع من ينفذها فقط.</p>
            <form method="post" :action="'/tasks' + (task.id ? '/' + task.id : '')">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $board }}">
                <div class="grid2">
                    <label class="wide">المهمة <input type="text" name="title" maxlength="150" required x-model="task.title" :disabled="task.locked"></label>
                    <label class="wide">التفاصيل <textarea name="details" maxlength="2000" x-model="task.details" :disabled="task.locked"></textarea></label>
                    <label>المكلف
                        <select name="assignee_id" x-model="task.assignee_id"><option value="">لم تُسند</option>@foreach ($staff as $person)<option value="{{ $person->id }}">{{ $person->name }} - {{ $person->role?->display_name }}</option>@endforeach</select>
                    </label>
                    <label>الموعد <input type="date" name="due_date" x-model="task.due_date" :disabled="task.locked"></label>
                    <label class="check wide"><input type="checkbox" name="urgent" value="1" x-model="task.urgent" :disabled="task.locked"> عاجلة</label>
                </div>
                <div class="foot"><button class="btn">حفظ</button><button type="button" class="btn sec" @click="$refs.form.close()">إغلاق</button></div>
            </form>
            <form method="post" :action="'/tasks/' + task.id + '/cancel'" x-show="task.id && !task.locked" style="margin-top: 16px; border-top: 1px solid #e3e8ef; padding-top: 12px">
                @csrf
                <div class="form-row"><label style="flex: 1 1 240px">سبب الإلغاء <input type="text" name="cancel_reason" minlength="5" maxlength="250" required></label><button class="btn bad">إلغاء المهمة</button></div>
            </form>
        </dialog>
    @endif
</div>
@endsection

@push('scripts')
<script>
function taskBoard(cards, token) {
    return {
        cards: cards, mine: false, dragged: null, over: '', failed: '', task: { urgent: false, locked: false }, // a checkbox whose value is undefined when the page opens is sent empty
        inColumn: function (key) { var self = this; return this.cards.filter(function (c) { return c.status === key && (!self.mine || c.mine); }); },
        edit: function (card) { this.task = Object.assign({}, card); this.$refs.form.showModal(); },
        move: async function (card, to) {
            var from = card.status;
            if (!to || to === from || card.moving) { return; }
            this.failed = ''; card.moving = true; card.status = to;
            var text = 'لم يُحفظ النقل. تحقق من الاتصال ثم أعده.';
            try {
                var res = await fetch('/tasks/' + card.id + '/move', { method: 'POST', body: JSON.stringify({ from: from, to: to }), credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token } });
                if (res.ok) { card.late = card.late && to !== 'DONE'; card.moving = false; return; }
                var body = await res.json();
                text = Object.values(body.errors || {}).flat().join(' ') || (res.status < 500 && body.message) || text;
            } catch (e) { /* the text above */ }
            card.status = from; card.moving = false; this.failed = text;
        },
    };
}
</script>
@endpush
