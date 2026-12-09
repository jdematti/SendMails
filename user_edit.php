<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

$id = normalize_int(query_string('id'), 0, 0);
$isNew = $id <= 0;
$pageTitle = $isNew ? 'Nuevo usuario' : 'Editar usuario';
$pageSubtitle = 'Alta y mantenimiento de usuarios del sistema.';
$error = '';
$roles = Access::roles();
$selectedRoleId = 0;
foreach ($roles as $r) if ($r['name']==='Usuario') $selectedRoleId=(int)$r['id'];
$overrides = [];
$branches = [];
$selectedBranchIds = [];
$user = [
    'id' => null,
    'username' => '',
    'full_name' => '',
    'email' => '',
    'role' => 'Usuario',
    'is_active' => 1,
    'must_change_password' => 1,
];

try {
    $branches = Auth::isAdmin() ? BranchRepository::active() : BranchRepository::forUser((int)Auth::currentUser()['id']);
    if (!$isNew) {
        $found = UserRepository::find($id);
        if (!$found) {
            throw new RuntimeException('Usuario no encontrado.');
        }
        $user = $found;
        if ($user['role']==='Admin' && !Auth::isAdmin()) throw new RuntimeException('No puedes editar al administrador protegido.');
        $selectedRoleId = $user['role']==='Admin' ? 0 : (int)($user['role_id'] ?? 0);
        $overrides = Access::overrides($id);
        $selectedBranchIds = BranchRepository::idsForUser($id);
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $selectedRoleId = (int) post_string('role_id');
    $overrides = [];
    foreach ((array)($_POST['permissions'] ?? []) as $code=>$value) {
        if ($value !== '') {
            $overrides[$code]=in_array($value,['0','1'],true) ? (int)$value : -1;
        }
    }
    $user = [
        'id' => $isNew ? null : $id,
        'username' => post_string('username'),
        'full_name' => post_string('full_name'),
        'email' => post_string('email'),
        'role' => $selectedRoleId === -1 ? 'Admin' : 'Usuario',
        'is_active' => isset($_POST['is_active']) ? 1 : 0,
        'must_change_password' => $isNew ? 1 : (int) ($user['must_change_password'] ?? 0),
    ];
    $postedBranchIds = $_POST['branch_ids'] ?? [];
    $selectedBranchIds = array_values(array_filter(
        array_map('intval', is_array($postedBranchIds) ? $postedBranchIds : []),
        static fn (int $value): bool => $value > 0
    ));

    try {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        $before = $isNew ? null : ['user'=>UserRepository::find($id), 'branches'=>BranchRepository::idsForUser($id)];
        if ($before) { unset($before['user']['password_hash']); }
        if (!Auth::isAdmin()) {
            $allowedBranches=array_column($branches,'id');
            if (array_diff($selectedBranchIds,$allowedBranches) || (!$isNew && array_diff(BranchRepository::idsForUser($id),$allowedBranches))) throw new RuntimeException('Solo puedes administrar usuarios de tus sucursales asignadas.');
        }
        $temporaryPassword = (string) ($_POST['temporary_password'] ?? '');
        if ($isNew) {
            $newUserId = UserRepository::create(
                (string) $user['username'],
                (string) $user['full_name'],
                (string) $user['email'],
                (string) $user['role'],
                $temporaryPassword,
                true
            );
            Access::saveUser($newUserId, max(0,$selectedRoleId), $overrides);
            BranchRepository::saveUserBranches($newUserId, $selectedBranchIds);
            $successMessage = 'Usuario creado. Debera cambiar la contraseña al ingresar.';
        } else {
            UserRepository::update(
                $id,
                (string) $user['username'],
                (string) $user['full_name'],
                (string) $user['email'],
                (string) $user['role'],
                (bool) $user['is_active']
            );
            Access::saveUser($id, max(0,$selectedRoleId), $overrides);
            BranchRepository::saveUserBranches($id, $selectedBranchIds);

            if (trim($temporaryPassword) !== '') {
                UserRepository::setPassword($id, $temporaryPassword, true);
                $successMessage = 'Usuario actualizado y contraseña temporal asignada.';
            } else {
                $successMessage = 'Usuario actualizado.';
            }
        }

        Access::audit('user.save', $isNew ? $newUserId : $id, $before, ['username'=>$user['username'],'email'=>$user['email'],'full_name'=>$user['full_name'],'role'=>$user['role'],'is_active'=>$user['is_active'],'branches'=>$selectedBranchIds,'password_reset'=>trim($temporaryPassword)!=='']);
        $pdo->commit();
        flash('success', $successMessage);
        redirect('users.php');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

require __DIR__ . '/app/layout/header.php';
?>

<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

<section class="card auth-settings-card">
    <form method="post" class="form-grid" data-wait-form>
        <?= csrf_field() ?>
        <div class="field">
            <label for="username">Usuario</label>
            <input id="username" name="username" value="<?= e($user['username']) ?>" required autocomplete="off">
        </div>
        <div class="field">
            <label for="full_name">Nombre</label>
            <input id="full_name" name="full_name" value="<?= e($user['full_name']) ?>" required>
        </div>
        <div class="field">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="<?= e($user['email']) ?>" required>
        </div>
        <div class="field">
            <label for="role_id">Rol</label>
            <select id="role_id" name="role_id" required>
                <option value="">Seleccionar rol</option>
                <?php if (Auth::isAdmin()): ?><option value="-1"<?= selected('Admin', (string)$user['role']) ?>>Admin (protegido)</option><?php endif; ?>
                <?php foreach ($roles as $role): ?>
                    <option value="<?= (int)$role['id'] ?>"<?= selected((string)$role['id'], (string)$selectedRoleId) ?>><?= e($role['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="hint">El rol y las excepciones se aplican en todas las sucursales asignadas. Admin conserva acceso total.</p>
        </div>
        <div class="field full">
            <details><summary>Excepciones y permisos efectivos</summary>
            <p class="hint">Heredar usa el rol. Denegar bloquea el permiso aunque el rol lo permita. Los cambios se aplican al guardar.</p>
            <?php $grants=Access::grants($selectedRoleId); require __DIR__.'/app/layout/user_permissions.php'; ?>
            </details>
        </div>
        <div class="field full">
            <label for="temporary_password"><?= $isNew ? 'Contraseña temporal' : 'Nueva contraseña temporal' ?></label>
            <input id="temporary_password" name="temporary_password" type="password" autocomplete="new-password"<?= $isNew ? ' required' : '' ?>>
            <p class="hint"><?= $isNew ? 'El usuario debera cambiarla al ingresar por primera vez.' : 'Completar solo si necesitas resetear la contraseña. El usuario debera cambiarla al ingresar.' ?></p>
        </div>
        <div class="field full">
            <label class="hint"><input type="checkbox" name="is_active" value="1"<?= checked((bool) $user['is_active']) ?>> Usuario activo</label>
        </div>
        <div class="field full">
            <label>Sucursales permitidas</label>
            <?php if (!$branches): ?>
                <p class="hint">No hay sucursales activas cargadas.</p>
            <?php else: ?>
                <div class="checkbox-grid">
                    <?php foreach ($branches as $branch): ?>
                        <label class="hint">
                            <input type="checkbox" name="branch_ids[]" value="<?= e((string) $branch['id']) ?>"<?= checked(in_array((int) $branch['id'], $selectedBranchIds, true)) ?>>
                            <?= e((string) $branch['name']) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="field full actions">
            <button type="submit">Guardar usuario</button>
            <a class="btn secondary" href="users.php" data-wait>Volver</a>
        </div>
    </form>
</section>

<?php require __DIR__ . '/app/layout/footer.php'; ?>
