<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Verify your email address</title>
  </head>
  <body style="font-family: Arial, sans-serif; line-height: 1.5;">
    <h2>Verify your email address</h2>

    <p>An account at {{ config('app.name') }} uses this email address.</p>

    <p><a href="{{ $verificationUrl }}">Confirm that this address is yours</a></p>

    <p>The link works once and expires on {{ $expiresAt }}.</p>

    <p>If you did not create the account, do not open the link. Nothing changes unless it is used.</p>
  </body>
</html>
