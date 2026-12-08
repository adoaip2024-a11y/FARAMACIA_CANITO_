<details class="catalog-panel" id="registrar-cargo" @if($errors->has('nombre_cargo')) open @endif>
    <summary class="catalog-link">Registrar un cargo nuevo</summary>
    <form method="POST" action="{{ route('personal.cargos.store') }}" class="catalog-form">
        @csrf
        @isset($empleado)<input type="hidden" name="empleado" value="{{ $empleado->getKey() }}">@endisset
        <div class="catalog-field">
            <label for="nombre_cargo">Nombre del cargo *</label>
            <input type="text" name="nombre_cargo" id="nombre_cargo" required maxlength="255" placeholder="Ej. Auxiliar de farmacia" value="{{ is_string(old('nombre_cargo')) ? old('nombre_cargo') : '' }}" aria-describedby="cargo-ayuda @error('nombre_cargo') cargo-error @enderror" @error('nombre_cargo') aria-invalid="true" @enderror>
            <p id="cargo-ayuda" class="catalog-form-help">Podrás asignar este cargo a varios empleados. Los permisos para entrar a los módulos se definen por separado.</p>
            @error('nombre_cargo')<p class="field-error" id="cargo-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="catalog-button-secondary">Guardar cargo</button>
    </form>
</details>
