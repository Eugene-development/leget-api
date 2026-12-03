<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\GraphQLException;
use App\Models\User;

/**
 * Доступ к каталогу B2B — компании-партнёры и их карточки.
 *
 * Каталог видят только вошедшие суперадмин, админ, менеджер, партнёр и
 * куратор. Проверяется способность `b2b.view` (карта прав в `Role`), а не имя
 * роли: новая роль получит доступ строкой в карте, без правки резолверов.
 *
 * Граница проходит здесь, а не в leget-main: GraphQL открыт браузеру, и
 * заглушка на странице сама по себе данные не прячет.
 *
 * Правило применяется к странице каталога, карточкам и поиску компаний.
 */
final class B2BAccess
{
    public const ABILITY = 'b2b.view';

    public const DENIED = 'B2B_ACCESS_DENIED';

    public function allows(mixed $user): bool
    {
        return $user instanceof User && $user->hasAbility(self::ABILITY);
    }

    public function authorize(mixed $user): void
    {
        if (! $this->allows($user)) {
            throw new GraphQLException('У вашей роли нет доступа к каталогу B2B.', self::DENIED);
        }
    }
}
