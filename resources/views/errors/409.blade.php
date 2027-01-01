@extends('layouts.app')

@section('title', 'Request Refused')

@section('content')
<div class="row justify-content-center mt-5">
    <div class="col-md-6 text-center">
        <h2 class="section-title">Request Refused</h2>
        <p>{{ $exception->getMessage() ?: 'This request could not be completed.' }}</p>
        <a href="{{ url()->previous() }}" class="btn btn-primary">
            <i class="bi bi-arrow-left me-1"></i>Go Back
        </a>
    </div>
</div>
@endsection
