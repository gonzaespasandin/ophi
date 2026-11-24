<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invitación a ophi</title>
    <style>
        body { margin: 0; font-family: system-ui, sans-serif; background: #f5f5f5; color: #111827; }
        main { max-width: 420px; margin: 0 auto; padding: 40px 20px; text-align: center; }
        .card { background: #fff; border-radius: 14px; padding: 28px 20px; box-shadow: 0 4px 16px rgba(0,0,0,.08); }
        .code { font-size: 28px; font-weight: 700; letter-spacing: .12em; color: #005B8E; margin: 12px 0 20px; }
        a.button { display: block; background: #007A50; color: #fff; text-decoration: none; padding: 14px; border-radius: 11px; font-weight: 600; }
        p { line-height: 1.5; color: #4B5563; }
    </style>
</head>
<body>
<main>
    <div class="card">
        <h1>{{ $name ? $name.' te invitó a su familia en ophi' : 'Te invitaron a ophi' }}</h1>
        <p>ophi te dice si un producto es apto para tus alergias, intolerancias o dieta, escaneando el código de barras.</p>
        <p>Abrí este enlace desde el teléfono con la app instalada, o instalala y usá este código:</p>
        <div class="code">{{ $code }}</div>
        <a class="button" href="https://play.google.com/store/apps/details?id={{ $package }}">Instalar ophi</a>
    </div>
</main>
</body>
</html>
