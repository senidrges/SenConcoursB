<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Retour à l’application</title>
    <style>
        body { font-family: system-ui, sans-serif; display: grid; place-items: center; min-height: 100vh; margin: 0; padding: 24px; box-sizing: border-box; text-align: center; color: #1f2937; background: #f5f7fa; }
        a { display: inline-block; margin-top: 16px; padding: 14px 24px; border-radius: 8px; background: #1976D2; color: #fff; text-decoration: none; font-weight: 600; }
    </style>
</head>
<body>
    <main>
        <h1>Retournez dans l’application</h1>
        <p>L’état de votre paiement s’y affichera automatiquement.</p>
        <a href="{{ $appUrl }}">Ouvrir l’application</a>
    </main>
    <script>window.location.href = @json($appUrl);</script>
</body>
</html>
