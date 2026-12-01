@echo off
chcp 65001 >nul
setlocal
cd /d "%~dp0"

REM ============================================================
REM  SGDI - A lancer en ARRIVANT sur un poste (desktop ou laptop)
REM  Récupère le travail fait sur l'autre poste, sans rien écraser.
REM ============================================================

echo ============================================================
echo   SGDI - Début de session sur %COMPUTERNAME%
echo ============================================================

for /f %%b in ('git rev-parse --abbrev-ref HEAD') do set BRANCHE=%%b
echo Branche de travail : %BRANCHE%
echo.

set "NOM="
for /f "delims=" %%u in ('git config user.name') do set "NOM=%%u"
if not defined NOM goto sans_identite

echo Interrogation de GitHub...
git fetch --prune origin
if errorlevel 1 (
    echo.
    echo [ERREUR] GitHub injoignable. Vérifiez la connexion internet, puis relancez.
    goto fin
)

git rev-parse --verify --quiet origin/%BRANCHE% >nul
if errorlevel 1 (
    echo.
    echo [ATTENTION] La branche %BRANCHE% n'existe pas sur GitHub.
    echo Lancez fin_session.bat pour l'y envoyer.
    goto fin
)

set AVANCE=0
set RETARD=0
for /f "tokens=1,2" %%a in ('git rev-list --left-right --count %BRANCHE%...origin/%BRANCHE%') do (
    set AVANCE=%%a
    set RETARD=%%b
)

set MODIFS=0
for /f %%n in ('git status --porcelain ^| find /c /v ""') do set MODIFS=%%n

if not "%AVANCE%"=="0" if not "%RETARD%"=="0" goto divergence
if not "%RETARD%"=="0" goto recuperer
if not "%AVANCE%"=="0" goto non_pousse

echo [OK] Ce poste est à jour avec GitHub.
goto modifs

:recuperer
echo %RETARD% modification(s) faite(s) sur l'autre poste : récupération...
git pull --ff-only origin %BRANCHE%
if errorlevel 1 (
    echo.
    echo [STOP] Récupération impossible : des fichiers modifiés ici entrent en conflit
    echo avec ceux de l'autre poste. Rien n'a été écrasé. Demandez de l'aide à Claude.
    goto fin
)
echo.
echo [OK] Ce poste est maintenant à jour.
goto modifs

:non_pousse
echo [ATTENTION] %AVANCE% enregistrement(s) de ce poste ne sont pas encore sur GitHub.
echo L'autre poste ne les a pas. Lancez fin_session.bat pour les envoyer.
goto modifs

:divergence
echo [STOP] Les deux postes ont évolué chacun de leur côté :
echo   - %AVANCE% enregistrement(s) uniquement sur ce poste
echo   - %RETARD% enregistrement(s) uniquement sur GitHub (autre poste)
echo Rien n'a été modifié. Demandez à Claude de réunir les deux versions.
goto fin

:sans_identite
echo [STOP] Git ne connaît pas votre nom sur ce poste : impossible d'enregistrer.
echo Exécutez une seule fois, avec le même nom et email que sur l'autre poste :
echo   git config --global user.name "VotreNom"
echo   git config --global user.email "votre@email"
goto fin

:modifs
if "%MODIFS%"=="0" goto fin
echo.
echo Fichiers modifiés sur ce poste et pas encore enregistrés :
git status --short

:fin
echo.
pause
