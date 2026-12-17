<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalar PrestaShop Central Manager</title>
<style>
* {box-sizing:border-box}
body {font:16px system-ui,sans-serif;background:#f1f5f9;color:#0f172a;margin:0;padding:1.25rem}
main {max-width:42rem;margin:2rem auto;background:#fff;border:1px solid #cbd5e1;border-radius:1rem;padding:clamp(1rem,5vw,2.5rem)}
h1 {margin-top:0;font-size:1.75rem}
p {line-height:1.5} code {overflow-wrap:anywhere}
fieldset {margin:1.5rem 0;padding:1rem;border:1px solid #cbd5e1;border-radius:.6rem}
legend,label {font-weight:600} label {display:block;margin:.65rem 0}
input {display:block;border:1px solid #64748b;border-radius:.35rem;width:100%;padding:.55rem;margin-top:.25rem;font:inherit;color:inherit}
button {background:#115e59;color:#fff;border:0;border-radius:.5rem;padding:.65rem 1rem;font:inherit;font-weight:600;cursor:pointer}
:focus-visible {outline:3px solid #0f766e;outline-offset:3px}
[role=alert] {background:#fef2f2;color:#991b1b;padding:.75rem;border-radius:.5rem}
</style>
</head>
<body>
<main>
<h1>Instalar PrestaShop Central Manager</h1>
<p>Desde el gestor de archivos del alojamiento, abre <code><?= htmlspecialchars($keyFile, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></code> y copia la clave para confirmar que administras este directorio.</p>
<?php if ($error !== ''): ?>
<p role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
<?php endif; ?>
<form method="post">
<label>Clave de instalación <input name="key" type="password" autocomplete="off" required></label>
<fieldset>
<legend>Base de datos existente</legend>
<label>Servidor <input name="host" value="localhost" maxlength="253" required></label>
<label>Puerto <input name="port" type="number" min="1" max="65535" value="3306" required></label>
<label>Nombre de la base de datos <input name="database" maxlength="64" required></label>
<label>Usuario de la base de datos <input name="db_user" maxlength="128" autocomplete="off" required></label>
<label>Contraseña de la base de datos <input name="db_password" type="password" autocomplete="off"></label>
</fieldset>
<fieldset>
<legend>Cuenta administradora</legend>
<label>Organización <input name="name" maxlength="120" required></label>
<label>Correo electrónico <input name="email" type="email" maxlength="180" autocomplete="username" required></label>
<label>Contraseña del administrador <input name="password" type="password" minlength="12" autocomplete="new-password" required></label>
</fieldset>
<button>Instalar panel</button>
</form>
</main>
</body>
</html>
