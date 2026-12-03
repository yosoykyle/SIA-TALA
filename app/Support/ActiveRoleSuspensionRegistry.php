<?php

namespace App\Support;

use App\Models\UserRoleSuspension;

class ActiveRoleSuspensionRegistry
{
    /** @var array<int, list<string>>|null */
    private ?array $byUser = null;

    /** @return list<string> */
    public function forUser(int $userId): array
    {
        if ($this->byUser === null) {
            $map = [];

            foreach (UserRoleSuspension::query()->active()->get(['user_id', 'role_name']) as $row) {
                $id = (int) $row->user_id;
                $role = $row->role_name;

                if (! is_string($role) || $role === '') {
                    continue;
                }

                $map[$id] ??= [];

                if (! in_array($role, $map[$id], true)) {
                    $map[$id][] = $role;
                }
            }

            $this->byUser = $map;
        }

        return $this->byUser[$userId] ?? [];
    }

    public function flush(): void
    {
        $this->byUser = null;
    }
}
