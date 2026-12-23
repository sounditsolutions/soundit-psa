<h1>{{ __('signing.change_order.title', ['number' => $number, 'version' => $agreementVersion]) }}</h1>
<p>{{ __('signing.change_order.intro', ['date' => $agreementDate, 'version' => $agreementVersion]) }} {{ __('signing.change_order.rest') }}</p>
@include('signing._change-order-table', ['rows' => $rows])
