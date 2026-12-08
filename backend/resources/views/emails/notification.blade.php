<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ $heading }}</title>
  </head>
  <body style="font-family: Arial, sans-serif; line-height: 1.5;">
    <h2>{{ $heading }}</h2>

    @if(!empty($body))
      <p style="white-space: pre-line;">{{ $body }}</p>
    @endif

    @if(!empty($url))
      <p><a href="{{ $url }}">Open in SkillTech</a></p>
    @endif
  </body>
</html>
