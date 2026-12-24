<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $dir }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="color-scheme" content="light dark"><title>{{ $title }}</title></head>
<body dir="{{ $dir }}" style="margin:0;padding:24px;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:16px;line-height:1.5">
<div style="max-width:560px;margin:0 auto">
<h1 style="margin:0 0 12px;font-size:20px;line-height:1.35">{{ $title }}</h1>
@foreach ($lines as $line)
<p style="margin:0 0 6px"><bdi>{{ $line }}</bdi></p>
@endforeach
<p style="margin:20px 0"><a href="{{ $link }}" style="font-weight:600">{{ $open }}</a></p>
<p style="margin:0;font-size:13px">{{ $why }}</p>
</div>
</body>
</html>
