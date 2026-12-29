<?php // The CSRF filter puts its message in the session. ?>
<?php $messages = array_filter([...array_values($errors), session('error')]) ?>

<?php if ($messages !== []): ?>
    <ul class="errors" role="alert">
        <?php foreach ($messages as $message): ?>
            <li><?= esc($message) ?></li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
