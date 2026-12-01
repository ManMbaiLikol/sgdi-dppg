@echo off
chcp 65001 >nul
setlocal
cd /d "%~dp0"

REM ============================================================
REM  SGDI - Mettre en ligne le travail de refonte-ui
REM  Railway déploie automatiquement la branche main : ce script
REM  fait passer refonte-ui dans main, après confirmation.
REM ============================================================

set SITE=https://sgdi-dppg-production.up.railway.app

echo ============================================================
echo   SGDI - Publication sur le site en ligne (Railway)
echo ============================================================

for /f %%b in ('git rev-parse --abbrev-ref HEAD') do set BRANCHE=%%b
if /i not "%BRANCHE%"=="refonte-ui" goto mauvaise_branche

set MODIFS=0
for /f %%n in ('git status --porcelain ^| find /c /v ""') do set MODIFS=%%n
if not "%MODIFS%"=="0" goto non_enregistre

echo Interrogation de GitHub...
git fetch --prune origin
if errorlevel 1 goto hors_ligne

REM refonte-ui doit être identique sur ce poste et sur GitHub
set AVANCE=0
set RETARD=0
for /f "tokens=1,2" %%a in ('git rev-list --left-right --count refonte-ui...origin/refonte-ui') do (
    set AVANCE=%%a
    set RETARD=%%b
)
if not "%RETARD%"=="0" goto retard
if not "%AVANCE%"=="0" goto non_pousse

REM main ne doit rien contenir qui manque à refonte-ui
git merge-base --is-ancestor origin/main refonte-ui
if errorlevel 1 goto main_diverge

set NB=0
for /f %%n in ('git rev-list --count origin/main..refonte-ui') do set NB=%%n
if "%NB%"=="0" goto rien

echo.
echo %NB% modification(s) vont partir en production :
echo ------------------------------------------------------------
git --no-pager log --format="  - %%s  [%%cd]" --date=format:%%d/%%m/%%Y origin/main..refonte-ui
echo ------------------------------------------------------------
echo Fichiers concernés :
git --no-pager diff --stat=100 origin/main refonte-ui
echo.
echo Le site %SITE% sera mis à jour
echo automatiquement par Railway dans les minutes qui suivent.
echo.
set "OK="
set /p "OK=Pour confirmer, tapez PUBLIER (autre chose = annuler) : "
if not "%OK%"=="PUBLIER" goto annule

git push origin refonte-ui:main
if errorlevel 1 goto echec_envoi
git fetch -q origin main:main

echo.
echo [OK] Publication envoyée. Railway redéploie le site : comptez 2 à 5 minutes.
echo Vérifiez ensuite : %SITE%
goto fin

:mauvaise_branche
echo [STOP] Vous êtes sur la branche %BRANCHE%. La publication se fait depuis refonte-ui.
echo Pour y revenir : git checkout refonte-ui
goto fin

:non_enregistre
echo [STOP] Des fichiers modifiés ne sont pas encore enregistrés.
echo Lancez d'abord fin_session.bat, puis relancez ce script.
git status --short
goto fin

:hors_ligne
echo [ERREUR] GitHub injoignable. Vérifiez la connexion internet, puis relancez.
goto fin

:retard
echo [STOP] GitHub contient du travail de l'autre poste absent d'ici.
echo Lancez d'abord debut_session.bat, vérifiez le site en local, puis relancez.
goto fin

:non_pousse
echo [STOP] Du travail de ce poste n'est pas encore sur GitHub.
echo Lancez d'abord fin_session.bat, puis relancez ce script.
goto fin

:main_diverge
echo [STOP] La branche main contient des modifications absentes de refonte-ui
echo (envoyées directement en production depuis un autre poste).
echo Rien n'a été publié. Demandez à Claude de réunir les deux versions.
goto fin

:rien
echo [OK] Rien à publier : le site en ligne a déjà tout le travail de refonte-ui.
goto fin

:annule
echo Publication annulée. Le site en ligne n'a pas changé.
goto fin

:echec_envoi
echo [ERREUR] La publication a été refusée par GitHub. Le site en ligne n'a pas changé.
goto fin

:fin
echo.
pause
