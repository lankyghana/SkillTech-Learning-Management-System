<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Activate your administrator account</title>
  </head>
  <body style="font-family: Arial, sans-serif; line-height: 1.5;">
    <h2>Activate your administrator account</h2>

    <p>An administrator of {{ config('app.name') }} has asked to give this email address administrator access.</p>

    <p><a href="{{ $activationUrl }}">Choose a new password and activate the account</a></p>

    <p>The link works once and expires on {{ $expiresAt }}.</p>

    <p>If you did not expect this, do not open the link. Nothing changes unless it is used. Tell an administrator you know.</p>
  </body>
</html>
