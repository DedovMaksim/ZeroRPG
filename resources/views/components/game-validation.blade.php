@if ($errors->any())
    <div class="mb-4 rounded-lg bg-red-50 p-4 text-sm text-red-800" role="alert">
        <p class="font-semibold">Проверьте введённые данные.</p>
        @if ($errors->has('amount'))
            <p>Количество должно быть целым числом не меньше 1.</p>
        @endif
    </div>
@endif
