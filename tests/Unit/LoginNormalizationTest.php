<?php

namespace Tests\Unit;

use App\Models\User;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class LoginNormalizationTest extends TestCase
{
    #[TestWith(['  ADMIN.CANITO  ', 'admin.canito'])]
    #[TestWith(['  ÁNGEL  ', 'ángel'])]
    #[TestWith([' Nombre Interno ', 'nombre interno'])]
    #[TestWith(["\t ADMIN \r\n", 'admin'])]
    #[TestWith([' 0 ', '0'])]
    public function test_login_is_normalized_when_creating_a_model(string $input, string $expected): void
    {
        $user = new User(['login' => $input]);

        $this->assertSame($expected, $user->getAttributes()['login']);
        $this->assertSame($expected, User::normalizeLogin($input));
        $this->assertSame($expected, User::normalizeLogin($expected));
    }

    public function test_modifying_a_hydrated_user_normalizes_the_value_before_persistence(): void
    {
        $user = new User;
        $user->setRawAttributes(['id_usuario' => 42, 'login' => 'anterior'], true);
        $user->exists = true;

        $user->fill(['login' => '  NUEVO.CANITO  ']);

        $this->assertSame(['login' => 'nuevo.canito'], $user->getDirty());
        $this->assertSame('anterior', $user->getRawOriginal('login'));
    }
}
