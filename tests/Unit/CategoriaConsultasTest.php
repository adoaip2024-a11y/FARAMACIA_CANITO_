<?php

namespace Tests\Unit;

use App\Models\Categoria;
use App\Models\Producto;
use App\Services\CatalogoAuxiliarService;
use App\Services\CategoriaAdministracionService;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CategoriaConsultasTest extends TestCase
{
    private ?ConnectionResolverInterface $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Model::getConnectionResolver();
        $connection = new MySqlConnection(static fn () => throw new LogicException('PDO prohibido en esta prueba unitaria.'), 'offline', '', ['driver' => 'mysql']);
        $resolver = new ConnectionResolver(['offline' => $connection]);
        $resolver->setDefaultConnection('offline');
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            Model::setConnectionResolver($this->previous);
        } else {
            Model::unsetConnectionResolver();
        }
        parent::tearDown();
    }

    #[TestWith(['', null, []])]
    #[TestWith(['  50%_!  ', 'INACTIVO', ['INACTIVO', '%50!%!_!!%', '%50!%!_!!%']])]
    public function test_query_reuses_physical_columns_literal_search_and_stable_order(string $search, ?string $state, array $bindings): void
    {
        $previous = Model::getConnectionResolver();
        $connection = new MySqlConnection(static fn () => throw new LogicException('PDO prohibido en esta prueba unitaria.'), 'offline', '', ['driver' => 'mysql']);
        $resolver = new ConnectionResolver(['offline' => $connection]);
        $resolver->setDefaultConnection('offline');
        Model::setConnectionResolver($resolver);
        try {
            $query = (new CategoriaAdministracionService(new CatalogoAuxiliarService))->consulta($search, $state);
            $sql = $query->toSql();
            $this->assertStringContainsString('from `categoria`', $sql);
            $this->assertStringContainsString('`producto`.`id_categoria`', $sql);
            $this->assertStringContainsString('`productos_count`', $sql);
            $this->assertStringContainsString('order by `nombre` asc, `id_categoria` asc', $sql);
            $this->assertSame($bindings, $query->getBindings());
            $this->assertStringNotContainsString('50%_!', $sql);
        } finally {
            if ($previous !== null) {
                Model::setConnectionResolver($previous);
            } else {
                Model::unsetConnectionResolver();
            }
        }
    }

    public function test_category_and_product_keep_their_original_mapping(): void
    {
        $this->assertSame('categoria', (new Categoria)->getTable());
        $this->assertSame('id_categoria', (new Categoria)->getKeyName());
        $this->assertFalse((new Categoria)->usesTimestamps());
        $this->assertSame('id_categoria', (new Producto)->categoria()->getForeignKeyName());
        $this->assertSame('id_categoria', (new Categoria)->productos()->getForeignKeyName());
    }
}
