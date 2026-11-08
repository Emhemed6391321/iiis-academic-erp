{{-- Official header: state, ministry, department, institute (branch). Logos are drawn by the renderer when `header.logos.show` is true. --}}
<table>
    <tr>
        <td class="center">
            <div>{{ $p['header']['gov'] }}</div>
            <div>{{ $p['header']['ministry'] }}</div>
            <div>{{ $p['header']['department'] }}</div>
            <div><strong>{{ $p['header']['institute'] }}</strong></div>
        </td>
    </tr>
</table>
