{{-- The one changes table. $rows is ChangeOrderDiff::table(). An empty Was or Becomes cell stays blank. --}}
<table width="100%" border="1" cellspacing="0" cellpadding="6">
<thead><tr><th>{{ __('signing.change_order.line') }}</th><th>{{ __('signing.change_order.what_changes') }}</th><th>{{ __('signing.change_order.was') }}</th><th>{{ __('signing.change_order.becomes') }}</th></tr></thead>
<tbody>
@foreach($rows as $row)
<tr><td>{{ $row['line'] }}</td><td>{{ $row['what'] }}</td><td>{{ $row['was'] }}</td><td>{{ $row['becomes'] }}</td></tr>
@endforeach
</tbody>
</table>
