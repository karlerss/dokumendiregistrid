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
        main.home { max-width: 39rem; margin-block: min(8vh, 5rem); overflow-wrap: anywhere }
        .contact, .byline { font-size: 1rem }
        article { margin-top: 3rem; padding-top: 2.5rem; border-top: 1px solid #a6babb }
        h2, h3 { font: 600 clamp(1.75rem, 5vw, 2.25rem)/1.15 Georgia, serif; letter-spacing: -.02em; text-wrap: balance; margin: 0 }
        h3 { font-size: 1.55rem; margin-top: 2.5rem }
        .byline { margin: .75rem 0 1.75rem; color: #435c63 }
        blockquote { margin: 1.5rem 0; padding-left: 1.25rem; border-left: 3px solid #185a60 }
    </style>
</head>
<body>
<main @class(['home' => $home])>
    <header>Dokumendiregistrid @unless($home) · HTTP 451 @endunless</header>
    @if($home)
        <h1>Portaal on suletud</h1>
        <p>Andmekaitse Inspektsiooni (AKI) 1. detsembri 2026. aasta ettekirjutuse tõttu oleme sulgenud avaliku juurdepääsu portaalile.</p>
        <p>Dokumente ei saa siin enam otsida, vaadata ega alla laadida.</p>
        <p class="contact">Küsimused ja taotlused · <!--email_off--><a href="mailto:karl.erss@gmail.com">karl.erss@gmail.com</a><!--/email_off--></p>

        @include('pressiteade')
    @else
        <h1>Juurdepääs on suletud</h1>
        <p>Andmekaitse Inspektsiooni ettekirjutuse tõttu ei ole see sisu avalikult kättesaadav.</p>
        <a href="{{ $url }}">Loe lähemalt portaali avalehelt</a>
    @endif
</main>
</body>
</html>
