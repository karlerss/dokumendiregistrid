<!doctype html>
<html lang="et">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $home ? 'Portaal on suletud' : 'Juurdepääs on suletud' }} · Dokumendiregistrid</title>
    <style>
        body { margin: 0; background: #f7f8f6; color: #172f39; font: 1.125rem/1.65 system-ui, sans-serif }
        main { max-width: 35rem; margin: min(17vh, 10rem) auto; padding: 0 1.5rem }
        header { border-top: 3px solid #185a60; padding-top: 1rem; font-size: .9rem; font-weight: 600 }
        h1 { font: 600 clamp(2.3rem, 7vw, 3.5rem)/1.1 Georgia, serif; letter-spacing: -.03em; margin: 3rem 0 1.5rem }
        a { color: #0c5961; text-underline-offset: .2em }
        footer { margin-top: 2rem; font-size: 1rem }
    </style>
</head>
<body>
<main>
    <header>Dokumendiregistrid @unless($home) · HTTP 451 @endunless</header>
    @if($home)
        <h1>Portaal on suletud</h1>
        <p>Andmekaitse Inspektsiooni (AKI) 1. detsembri 2026. aasta ettekirjutuse tõttu oleme sulgenud avaliku juurdepääsu portaalile.</p>
        <p>Dokumente ei saa siin enam otsida, vaadata ega alla laadida.</p>
        <footer>Küsimused ja taotlused · <!--email_off--><a href="mailto:karl.erss@gmail.com">karl.erss@gmail.com</a><!--/email_off--></footer>
    @else
        <h1>Juurdepääs on suletud</h1>
        <p>Andmekaitse Inspektsiooni ettekirjutuse tõttu ei ole see sisu avalikult kättesaadav.</p>
        <a href="{{ $url }}">Loe lähemalt portaali avalehelt</a>
    @endif
</main>
</body>
</html>
