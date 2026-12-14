@extends('layouts.app')

@section('title', 'Hors ligne')
@section('body-class', 'zm-home')

@section('content')
<main class="container text-center py-5">
    <img src="{{ asset('favicon.svg') }}" alt="" width="72" height="72" class="mb-4">
    <h1 class="h3">Pas de connexion</h1>
    <p class="text-secondary">Une réunion a besoin d'Internet. Vérifiez votre connexion, puis réessayez.</p>
    <button class="btn btn-zm" onclick="location.reload()"><i class="fa-solid fa-rotate-right me-2"></i>Réessayer</button>
</main>
@endsection
