{{-- Signatures of a printed sheet of the dashboard: the slots switched on in the signatures page. $code: the document, $signs: Alpine
     expression of the signatories sent by the server, $print: expression of who printed it (optional). --}}
<div class="tail">
    <table class="sign" style="margin-top: 16px;">
        <tr>
            <template x-for="(s, i) in ['prepared_by', 'verified_by', 'approved_by'].map(k => getSignatoryInfo('{{ $code }}', k, '', '', {{ $signs }})).filter(s => s.title || s.name)" :key="i">
                <td class="center">
                    <div class="who" x-text="s.title || s.label"></div>
                    <div class="name" x-text="s.name"></div>
                    <div class="line"></div>
                    <div class="stamp-label">الختم</div>
                </td>
            </template>
        </tr>
    </table>
    @if (! empty($print))
        <div class="muted doc-foot" style="padding-top: 6px;">طُبعت بواسطة: <span x-text="{{ $print }}"></span></div>
    @endif
</div>
