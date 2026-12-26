@extends('layout')

@section('title', 'Logi sisse')

@section('content')
    <div class="container mx-auto px-4">
        <div class="max-w-md mx-auto mt-16">
            <x-bladewind.card>
                <x-slot:header>
                    <h2 class="text-2xl font-bold">Logi sisse</h2>
                </x-slot:header>
                @if($errors->any())
                    <x-bladewind.alert type="error" :message="$errors->first()"/>
                @endif
                <form action="{{ route('login.submit') }}" method="post">
                    @csrf
                    <label class="block mb-4">E-posti aadress
                        <input type="email" name="email" autocomplete="username" required
                               value="{{ old('email') }}" class="block w-full border rounded p-2"/>
                    </label>
                    <label class="block mb-4">Parool
                        <input type="password" name="password" autocomplete="current-password" required
                               class="block w-full border rounded p-2"/>
                    </label>
                    <x-bladewind.button can_submit="true" class="w-full">Logi sisse</x-bladewind.button>
                </form>
            </x-bladewind.card>
        </div>
    </div>
@endsection
