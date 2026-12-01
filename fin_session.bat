@echo off
chcp 65001 >nul
setlocal
cd /d "%~dp0"

REM ============================================================
REM  SGDI - A lancer en QUITTANT un poste (desktop ou laptop)
REM  Enregistre le travail et l'envoie sur GitHub pour l'autre poste.
REM ============================================================

echo ============================================================
echo   SGDI - Fin de session sur %COMPUTERNAME%
echo ============================================================

for /f %%b in ('git rev-parse --abbrev-ref HEAD') do set BRANCHE=%%b
echo Branche de travail : %BRANCHE%
echo.

echo Interrogation de GitHub...
git fetch --prune origin
if errorlevel 1 (
    echo.
    echo [ERREUR] GitHub injoignable. Vérifiez la connexion internet, puis relancez.
    goto fin
)

REM Refuser d'envoyer si l'autre poste a envoyé du travail entre-temps
set RETARD=0
git rev-parse --verify --quiet origin/%BRANCHE% >nul
if errorlevel 1 goto etat
for /f %%n in ('git rev-list --count %BRANCHE%..origin/%BRANCHE%') do set RETARD=%%n
if "%RETARD%"=="0" goto etat
echo [STOP] GitHub contient %RETARD% modification(s) venant de l'autre poste.
echo Lancez d'abord debut_session.bat, puis relancez fin_session.bat.
goto fin

:etat
set MODIFS=0
for /f %%n in ('git status --porcelain ^| find /c /v ""') do set MODIFS=%%n
if "%MODIFS%"=="0" goto envoyer

echo Fichiers modifiés sur ce poste :
git status --short
echo.
set "MSG="
set /p "MSG=Décrivez en quelques mots ce que vous avez fait (Entrée seule = annuler) : "
if not defined MSG (
    echo Annulé : rien n'a été enregistré.
    goto fin
)
set "MSG=%MSG:"='%"

git add -A
git commit -q -m "%MSG%"
if errorlevel 1 (
    echo [ERREUR] L'enregistrement a échoué. Rien n'a été envoyé.
    goto fin
)
echo [OK] Travail enregistré.

:envoyer
set AVANCE=1
git rev-parse --verify --quiet origin/%BRANCHE% >nul
if errorlevel 1 goto confirmer
for /f %%n in ('git rev-list --count origin/%BRANCHE%..%BRANCHE%') do set AVANCE=%%n
if "%AVANCE%"=="0" (
    echo [OK] Rien à envoyer : GitHub est déjà à jour.
    goto fin
)

:confirmer
if /i not "%BRANCHE%"=="main" goto pousser
echo.
echo [ATTENTION] Vous êtes sur la branche main : l'envoi peut mettre à jour
echo le site en ligne (Railway).
set "OK="
set /p "OK=Confirmer l'envoi ? (O/N) : "
if /i not "%OK%"=="O" (
    echo Envoi annulé. Le travail reste enregistré sur ce poste uniquement.
    goto fin
)

:pousser
git push -u origin %BRANCHE%
if errorlevel 1 (
    echo.
    echo [ERREUR] Envoi vers GitHub impossible. Le travail reste enregistré ici.
    goto fin
)
echo.
echo [OK] Travail envoyé sur GitHub. L'autre poste le récupérera avec debut_session.bat.

:fin
echo.
pause
