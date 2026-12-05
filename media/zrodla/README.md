# Grafiki Samo Sedno

Źródła grafik z katalogu `media/`. Każdy plik HTML ma dokładny rozmiar grafiki; PNG powstaje
ze zrzutu ekranu w Chrome bez interfejsu (czcionki ładują się z Google Fonts, więc potrzebny jest internet):

```sh
CH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
"$CH" --headless=new --hide-scrollbars --virtual-time-budget=5000 --window-size=720,720  --screenshot=../samo-sedno-profil-znak.png "file://$PWD/profil-znak.html"
"$CH" --headless=new --hide-scrollbars --virtual-time-budget=5000 --window-size=720,720  --screenshot=../samo-sedno-profil.png      "file://$PWD/profil.html"
"$CH" --headless=new --hide-scrollbars --virtual-time-budget=5000 --window-size=1640,924 --screenshot=../samo-sedno-tlo.png         "file://$PWD/tlo.html"
"$CH" --headless=new --hide-scrollbars --virtual-time-budget=5000 --window-size=1200,630  --screenshot=../samo-sedno-og.png          "file://$PWD/og.html"
"$CH" --headless=new --hide-scrollbars --virtual-time-budget=5000 --window-size=1080,1350 --screenshot=../samo-sedno-post-powitalny.png "file://$PWD/post-powitalny.html"
```

- `samo-sedno-profil-znak.png`: zdjęcie profilowe na Facebooku (720×720, czytelne w kółku 40 px)
- `samo-sedno-profil.png`: wariant zdjęcia profilowego z napisem
- `samo-sedno-tlo.png`: zdjęcie w tle na Facebooku (1640×924: telefon pokazuje całość, komputer środkowy pas 1640×624; treść w bloku 860 px na środku)
- `samo-sedno-post-powitalny.png`: grafika do przypiętego posta powitalnego (1080×1350, pion 4:5)
- `samo-sedno-og.png`: podgląd linku do strony na Facebooku, w Messengerze itp. (1200×630, `og:image`)
