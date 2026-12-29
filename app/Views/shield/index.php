<!DOCTYPE html>
<html>
<head>
    <title>User management</title>
</head>
<body>

<h1>User management</h1>

<?= view('shield/messages', ['errors' => []]) ?>

<?php if ($canCreate): ?>
<p>
    <a href="<?= site_url('shield/create');?>">create user</a>
</p>
<?php endif ?>

<table border="1" cellpadding="5">
    <thead>
    <tr>
        <th>ID</th>
        <th>Username</th>
        <th>Email</th>
        <th>Groups</th>
        <th>Actions</th>
    </tr>
    </thead>

    <tbody>

    <?php foreach ($rows as $row): ?>
        <?php $user = $row['user'] ?>

        <tr>
            <td><?= esc($user->id) ?></td>
            <td><?= esc($user->username) ?></td>
            <td><?= esc($user->email) ?></td>

            <td>
                <?= esc(implode(', ', $user->getGroups())) ?>
            </td>

            <td>
                <?php if ($row['canEdit']): ?>
                    <a href="<?= site_url('shield/edit/' . $user->id) ?>">Edit</a>
                <?php endif ?>

                <?php if ($row['canChangeGroups']): ?>
                    <a href="<?= site_url('shield/permissions/' . $user->id) ?>">Permissions</a>
                <?php endif ?>

                <?php if ($row['canDelete']): ?>
                    <?php // No JavaScript: the Content Security Policy blocks inline scripts. ?>
                    <details>
                        <summary>Remove</summary>
                        <form method="post" action="<?= site_url('shield/delete/' . $user->id) ?>">
                            <?= csrf_field() ?>
                            Remove <?= esc($user->username) ?>?
                            <button type="submit">Yes, remove this user</button>
                        </form>
                    </details>
                <?php endif ?>
            </td>
        </tr>

    <?php endforeach ?>

    </tbody>
</table>

</body>
</html>