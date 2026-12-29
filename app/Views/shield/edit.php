<!DOCTYPE html>
<html>
<head>
    <title>Gebruiker wijzigen</title>
</head>
<body>

<h1>Gebruiker wijzigen</h1>

<?= view('shield/messages', ['errors' => $errors]) ?>

<form method="post" action="/shield/update/<?= esc($user->id) ?>">
    <?= csrf_field() ?>

	<p>
        <label>Gebruikersnaam</label><br>
        <input
            type="text"
            name="username"
            value="<?= esc($input['username'] ?? '') ?>">
    </p>

    <p>
        <label>Email</label><br>
        <input
            type="email"
            name="email"
            value="<?= esc($input['email'] ?? '') ?>">
    </p>

    <p>
        <label>Nieuw wachtwoord</label><br>
        <input
            type="password"
            name="password">
        <br>
        Leeg laten om niet te wijzigen.
    </p>

    <button type="submit">
        Opslaan
    </button>

</form>

<p>
    <a href="<?= site_url('shield') ?>">Terug</a>
</p>