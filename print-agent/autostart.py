"""
Autostart bei der Anmeldung, ohne Fenster, ohne Admin-Rechte.

Bevorzugt eine Aufgabe in der Aufgabenplanung (Task Scheduler COM-API): Anmelde-Trigger für den
eigenen Benutzer, kein Zeitlimit, Neustart nach Absturz. Klappt das nicht (Richtlinien), dann
der Run-Schlüssel des Benutzers in der Registry.
"""

import logging
import os
from pathlib import Path

log = logging.getLogger("agent.autostart")

AUFGABE = "Inventar Druck-Agent"
RUN_SCHLUESSEL = r"Software\Microsoft\Windows\CurrentVersion\Run"
RUN_NAME = "InventarDruckAgent"

# Task Scheduler Konstanten
TASK_TRIGGER_LOGON = 9
TASK_ACTION_EXEC = 0
TASK_CREATE_OR_UPDATE = 6
TASK_LOGON_INTERACTIVE_TOKEN = 3
TASK_RUNLEVEL_LUA = 0
TASK_INSTANCES_IGNORE_NEW = 2


def _benutzer() -> str:
    return f"{os.environ.get('USERDOMAIN', '')}\{os.environ.get('USERNAME', '')}".lstrip("\\")


def einrichten(exe: Path) -> str:
    """Richtet den Autostart ein (oder aktualisiert ihn). Gibt zurück, wie."""
    try:
        _aufgabe(exe)
        _run_entfernen()
        return "Aufgabenplanung"
    except Exception as e:
        log.warning("Aufgabenplanung nicht möglich (%s), nehme den Run-Schlüssel.", e)
        _run_setzen(exe)
        return "Registry (Run)"


def entfernen() -> None:
    try:
        import pythoncom
        import win32com.client

        pythoncom.CoInitialize()
        dienst = win32com.client.Dispatch("Schedule.Service")
        dienst.Connect()
        dienst.GetFolder("\\").DeleteTask(AUFGABE, 0)
    except Exception as e:
        log.debug("Aufgabe nicht entfernt: %s", e)
    _run_entfernen()


def _aufgabe(exe: Path) -> None:
    import pythoncom
    import win32com.client

    pythoncom.CoInitialize()
    dienst = win32com.client.Dispatch("Schedule.Service")
    dienst.Connect()
    td = dienst.NewTask(0)
    td.RegistrationInfo.Description = "Druckt Etiketten der Inventarverwaltung (druck-agent.exe)"

    einst = td.Settings
    einst.ExecutionTimeLimit = "PT0S"  # sonst beendet Windows die Aufgabe nach 3 Tagen
    einst.DisallowStartIfOnBatteries = False
    einst.StopIfGoingOnBatteries = False
    einst.MultipleInstances = TASK_INSTANCES_IGNORE_NEW
    einst.RestartInterval = "PT1M"
    einst.RestartCount = 999
    einst.StartWhenAvailable = True

    td.Principal.UserId = _benutzer()
    td.Principal.LogonType = TASK_LOGON_INTERACTIVE_TOKEN
    td.Principal.RunLevel = TASK_RUNLEVEL_LUA

    ausloeser = td.Triggers.Create(TASK_TRIGGER_LOGON)
    ausloeser.UserId = _benutzer()

    aktion = td.Actions.Create(TASK_ACTION_EXEC)
    aktion.Path = str(exe)
    aktion.WorkingDirectory = str(exe.parent)

    dienst.GetFolder("\\").RegisterTaskDefinition(
        AUFGABE, td, TASK_CREATE_OR_UPDATE, None, None, TASK_LOGON_INTERACTIVE_TOKEN, None)


def _run_setzen(exe: Path) -> None:
    import winreg

    with winreg.OpenKey(winreg.HKEY_CURRENT_USER, RUN_SCHLUESSEL, 0, winreg.KEY_SET_VALUE) as k:
        winreg.SetValueEx(k, RUN_NAME, 0, winreg.REG_SZ, f'"{exe}"')


def _run_entfernen() -> None:
    try:
        import winreg

        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, RUN_SCHLUESSEL, 0, winreg.KEY_SET_VALUE) as k:
            winreg.DeleteValue(k, RUN_NAME)
    except (OSError, ImportError):
        pass
