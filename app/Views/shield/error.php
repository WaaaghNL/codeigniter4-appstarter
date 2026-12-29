<!DOCTYPE html>
<html>
<head>
    <title>Fout</title>
</head>
<body>

<h1>Fout</h1>

<?= view('shield/messages', ['errors' => $errors]) ?>

<p>
    <a href="<?= site_url('shield') ?>">Terug</a>
</p>

</body>
</html>
