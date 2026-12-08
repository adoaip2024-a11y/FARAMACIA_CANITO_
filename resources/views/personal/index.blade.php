<x-layouts.app title="Personal">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="personal" />
        <main id="main-content" class="catalog-main">
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">EMPLEADOS Y CUENTAS</p><h1>Personal</h1><p>Registra a los empleados y crea la cuenta con la que cada uno inicia sesión. Nadie se elimina: se desactiva para conservar el historial.</p></div>
                <a class="catalog-button" href="{{ route('personal.create') }}">Nuevo empleado</a>
            </header>
            @include('inventario.avisos')
            @include('personal.registrar-cargo')
            <p class="catalog-form-help">Cargos disponibles: {{ $roles->pluck('nombre')->join(', ') }}</p>
            <form method="GET" action="{{ route('personal.index') }}" class="catalog-panel" role="search">
                <div class="catalog-form-grid">
                    <div class="catalog-field"><label for="buscar">Nombre, apellido, CI o usuario</label><input type="search" id="buscar" name="buscar" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}" placeholder="Buscar empleado"></div>
                    <div class="catalog-field"><label for="estado">Estado del empleado</label><select id="estado" name="estado"><option value="">Todos</option>@foreach(['ACTIVO' => 'Activos', 'INACTIVO' => 'Inactivos'] as $valor => $texto)<option value="{{ $valor }}" @selected(($filtros['estado'] ?? '') === $valor)>{{ $texto }}</option>@endforeach</select></div>
                </div>
                <div class="catalog-form-footer"><a class="catalog-button-secondary" href="{{ route('personal.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Buscar</button></div>
            </form>
            <section class="catalog-results" aria-labelledby="personal-heading">
                <div class="catalog-results-heading"><h2 id="personal-heading">Empleados registrados</h2><span>{{ $empleados->firstItem() ?? 0 }}–{{ $empleados->lastItem() ?? 0 }} de {{ $empleados->total() }}</span></div>
                <div class="catalog-table-scroll" role="region" aria-label="Tabla de empleados" tabindex="0">
                    <table class="catalog-table"><thead><tr><th scope="col">Empleado</th><th scope="col">CI</th><th scope="col">Teléfono</th><th scope="col">Usuario</th><th scope="col">Cargo</th><th scope="col">Acceso</th><th scope="col">Acciones</th></tr></thead><tbody>
                        @forelse($empleados as $empleado)
                            @php $acceso = $personal->acceso($empleado); @endphp
                            <tr>
                                <td><a class="catalog-product-name" href="{{ route('personal.show', $empleado) }}">{{ $empleado->fullName() }}</a><span class="catalog-secondary">{{ $empleado->estado === 'ACTIVO' ? 'Activo' : 'Inactivo' }} · desde {{ $empleado->fecha_contratacion->format('d/m/Y') }}</span></td>
                                <td>{{ $empleado->ci }}</td>
                                <td>{{ $empleado->telefono ?? '—' }}</td>
                                <td>{{ $empleado->usuario?->login ?? '—' }}</td>
                                <td>{{ $empleado->usuario?->rol?->nombre ?? '—' }}</td>
                                <td><span @class(['panel-status', 'is-good' => $acceso['habilitada'], 'is-notice' => ! $acceso['habilitada']])>{{ $acceso['texto'] }}</span></td>
                                <td><a class="catalog-detail-link" href="{{ route('personal.show', $empleado) }}">Consultar</a> · <a class="catalog-detail-link" href="{{ route('personal.edit', $empleado) }}">Editar</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="7">No hay empleados con estos criterios. Puedes registrar un empleado nuevo.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                <div class="catalog-pagination"><p>Página {{ $empleados->currentPage() }} de {{ $empleados->lastPage() }}</p>{{ $empleados->onEachSide(1)->links() }}</div>
            </section>
        </main>
    </div>
</x-layouts.app>
