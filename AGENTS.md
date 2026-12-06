# Farmacia Canito: instrucciones del proyecto

Lee `README.md` y `docs/ESTADO_PROYECTO.md` al empezar. Consulta `docs/ARQUITECTURA.md`, `docs/DECISIONES_TECNICAS.md`, `docs/BASE_DE_DATOS.md` y `docs/RECUPERACION.md` antes de intervenir en su ámbito. La autorización vigente del propietario define el alcance de cada tarea.

## Seguridad y continuidad

- Proyecto local existente: `D:\xampp\htdocs\farmacia`. Producción: MariaDB 3306, base `farmacia`; nunca utilizarla para pruebas. No conectar a producción ni ejecutar escrituras sin autorización explícita para esa etapa.
- MariaDB 3317 es recuperación/pruebas independientes; no asumir que está encendida ni que cualquier base es desechable. Verificar host, puerto, PID, ejecutable, datadir, base exacta y permisos antes de operar. Conservar `read_only=1`; no cambiar cuentas o privilegios para superar un bloqueo.
- No ejecutar migraciones ni modificar las 41 migraciones existentes, `.env`, `bootstrap/app.php`, configuración privada, cuentas o servicios sin autorización expresa. No ejecutar DDL, seeds, factories de persistencia ni pruebas SQL en copias conservadas.
- El arranque de producción usa un perfil privado con destino fijo. No cambiarlo para que funcionen pruebas. Una auditoría sin escrituras tampoco debe enviar GET a producción: el driver de sesiones `database` puede insertar, actualizar o eliminar sesiones vencidas.
- `composer setup` ejecuta migración/seed y cambia la clave; `composer test` limpia configuración. No usarlos como comandos de verificación rutinaria. Preferir inspección o PHPUnit aislado, con alcance y entorno previamente comprobados.
- No limpiar ni reconstruir cachés indiscriminadamente. Respaldar y verificar la caché concreta antes de cualquier activación autorizada. No reiniciar XAMPP ni abrir puertos para resolver un error sin aprobación.
- Los respaldos SQL, `.env`, DPAPI, credenciales, logs, bases SQLite y evidencias con datos privados nunca se publican. Revisar nombres y contenidos antes de seleccionar archivos para Git; nunca imprimir secretos.
- El repositorio oficial es `https://github.com/adoaip2024-a11y/FARAMACIA_CANITO_.git`. `main` conserva `v0.1.0-base` (`d263c0f`). `feature/catalogos-clientes` contiene Categorías (`78b8bcc`) y `feature/catalogos-farmaceuticos` continúa con Formas farmacéuticas y Unidades de medida (`b1ec23a`). `v0.2.0-catalogos` identifica el avance con su documentación.
- Antes de transferir ramas, etiquetas o commits, verificar la URL efectiva, la visibilidad privada del repositorio en GitHub y las referencias remotas. Requiere autorización para publicar o integrar. Usar el gestor de credenciales, revisar los objetos salientes y conservar el historial.
- `.gitignore` excluye credenciales, datos, respaldos, evidencias y metadatos operativos privados. Solo las dos plantillas SQL de infraestructura revisadas son excepciones. Los datos del seeder inicial y de su prueba son ficticios; no ejecutarlos para alterar al administrador existente.
- Conservar el historial remoto. Proponer ramas `feature/...`, commits pequeños, pull requests y tags de versiones verificadas. No ejecutar force push, reset destructivo, borrados de ramas ni `git add .`; un push necesita revisión del inventario y autorización.
- Distinguir implementación, activación web y configuración comercial. Un modelo, endpoint JSON o factory no es un CRUD terminado. Una pantalla renderizada no demuestra que pueda completarse una compra o una venta.
- Documentar qué se comprobó realmente, cuándo y en qué entorno. Las pruebas anteriores en copias no certifican el estado actual de producción. Si cambia una decisión, actualizar el estado y las decisiones sin borrar evidencia histórica.
- Usar las 37 tablas existentes y conservar las reglas de negocio de `docs/DECISIONES_TECNICAS.md`. No inventar atributos, relaciones o identificadores de catálogos; no copiar IDs de pruebas a producción.
- No avanzar automáticamente a otro módulo. Detenerse ante incompatibilidades estructurales o fuera del alcance y presentar el cambio concreto necesario.

## Estado que el siguiente asistente debe conocer

XAMPP sirve el avance funcional `b1ec23a` con 63 rutas en caché. Categorías tiene administración activa y se comprobó con una sesión administrativa existente. Formas farmacéuticas y medidas tienen administración activa, validación de guardados en MariaDB desechable y vistas comprobadas en la instalación. El recorrido web autenticado de esos formularios y de productos sigue pendiente.

Productos, presentaciones, proveedores, compras, inventario y ventas tienen servicios y pantallas. El selector de ventas busca clientes y resuelve el cliente genérico. La administración de clientes sigue pendiente. Para mejoras de producto, usar las relaciones y catálogos existentes y revisar por separado el precio de venta en `unidad_comercial`, el costo en `detalle_compra` y la política de habilitación. Consultar la matriz y prioridades en `docs/ESTADO_PROYECTO.md`.

Para otro asistente, partir de la etiqueta `v0.2.0-catalogos` o de su commit en la rama publicada una vez verificados en GitHub. Crear una rama para la siguiente tarea autorizada. Conservar `main`, resolver correcciones con commits pequeños, probar en un entorno aislado y registrar resultados comprobados y limitaciones concretas.

No iniciar MariaDB 3316/3317, el servidor 8000 ni un visor de evidencias por rutina. No modificar las bases de recuperación o pruebas anteriores.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.3. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
