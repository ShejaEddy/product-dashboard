#!/usr/bin/env python3
"""Relay paired Product Desk jobs to the local Codex stdio app server."""
import argparse
import atexit
import json
from pathlib import Path
import queue
import re
import shutil
import signal
import subprocess
import sys
import threading
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parent.parent
READ_TOOLS = ["get_issue", "get_issue_comments", "search_issues", "get_issue_fields_schema", "get_project", "get_saved_issue_searches", "find_projects", "get_article", "search_articles", "find_user", "get_current_user"]


def redact(value):
    if isinstance(value, dict):
        return {key: ("[redacted]" if re.search(r"password|secret|authorization|access_token|api_key", key, re.I) else redact(item)) for key, item in value.items()}
    if isinstance(value, list):
        return [redact(item) for item in value]
    if isinstance(value, str):
        return re.sub(r"(?i)(bearer\s+|(?:password|token|secret|api_key)[=:]\s*)[^\s,;]+", r"\1[redacted]", value)
    return value


class AppServer:
    def __init__(self, executable, callback=lambda message: None):
        arguments = [executable, "app-server", "--stdio"]
        self.process = subprocess.Popen(arguments, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, bufsize=1)
        self.messages = queue.Queue()
        self.responses = {}
        self.counter = 0
        self.callback = callback
        self.tick = lambda: None
        threading.Thread(target=self.read, daemon=True).start()
        atexit.register(self.close)
        self.request("initialize", {"clientInfo": {"name": "bildau-product-desk", "version": "1.0"}})
        self.send({"method": "initialized", "params": {}})
        effective = self.request("config/read", {"includeLayers": False})
        self.restrictions = {}
        for name in effective.get("config", {}).get("mcp_servers", {}):
            prefix = "mcp_servers." + name
            self.restrictions[prefix + (".enabled_tools" if "youtrack" in name.lower() else ".enabled")] = READ_TOOLS if "youtrack" in name.lower() else False

    def read(self):
        for line in self.process.stdout:
            try:
                self.messages.put(json.loads(line))
            except json.JSONDecodeError:
                continue

    def send(self, message):
        self.process.stdin.write(json.dumps(message) + "\n")
        self.process.stdin.flush()

    def pump(self, timeout=0.25):
        if self.process.poll() is not None:
            raise RuntimeError("Codex app server stopped. No task was automatically replayed.")
        try:
            message = self.messages.get(timeout=timeout)
        except queue.Empty:
            self.tick()
            return
        if "id" in message and "method" not in message:
            self.responses[message["id"]] = message
        else:
            self.callback(message)
        self.tick()

    def request(self, method, parameters, timeout=120):
        self.counter += 1
        identifier = self.counter
        self.send({"id": identifier, "method": method, "params": parameters})
        deadline = time.monotonic() + timeout
        while identifier not in self.responses:
            if time.monotonic() > deadline:
                raise RuntimeError("Codex protocol request timed out: " + method)
            self.pump()
        response = self.responses.pop(identifier)
        if response.get("error"):
            raise RuntimeError(str(redact(response["error"].get("message", "Codex request rejected"))))
        return response.get("result", {})

    def close(self):
        if self.process.poll() is None:
            self.process.terminate()
            try:
                self.process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                self.process.kill()


class Companion:
    def __init__(self, url, executable):
        self.url = url.rstrip("/")
        self.token = (ROOT / "storage/app/private/local-agent-token").read_text().strip()
        self.server = AppServer(executable)
        self.server.callback = self.event
        self.current = None
        self.progress = []
        self.result = ""
        self.finished = False
        self.pending = None
        self.cancel_requested = False
        self.last_flush = self.last_control = self.last_heartbeat = 0
        self.progress_dirty = False
        self.health = {"mode": "service", "authenticated": False, "models": [], "skills": [], "workspace": str(ROOT.parent), "dashboard_path": str(ROOT), "capabilities": {"browser": "Requires verification in a run; dashboard permissions are not inherited."}}

    def api(self, endpoint, payload=None):
        request = Request(self.url + "/local-agent/" + endpoint, data=json.dumps(payload or {}).encode(), headers={"Authorization": "Bearer " + self.token, "Content-Type": "application/json", "Accept": "application/json"})
        try:
            with urlopen(request, timeout=120 if endpoint == "next" else 20) as response:
                return json.load(response)
        except HTTPError as error:
            if error.code == 409:
                return json.loads(error.read())
            raise RuntimeError("Local companion callback rejected (HTTP " + str(error.code) + ").") from None

    def discover(self, selected_workspace=None):
        account = self.server.request("account/read", {"refreshToken": False})
        self.health["authenticated"] = bool(account.get("account")) or not account.get("requiresOpenaiAuth", True)
        models, cursor = [], None
        self.model_efforts = {}
        while True:
            parameters = {"limit": 100, "includeHidden": False}
            if cursor:
                parameters["cursor"] = cursor
            result = self.server.request("model/list", parameters)
            for model in result.get("data", []):
                self.model_efforts[model.get("model", model["id"])] = [entry["reasoningEffort"] for entry in model.get("supportedReasoningEfforts", [])]
            models.extend({"id": model.get("model", model["id"]), "name": model.get("displayName", model.get("model", model["id"]))} for model in result.get("data", []) if not model.get("hidden"))
            cursor = result.get("nextCursor")
            if not cursor:
                break
        self.health["models"] = models
        response = self.heartbeat()
        workspace = selected_workspace or response.get("workspace") or str(ROOT.parent)
        self.health["workspace"] = workspace
        skills = self.server.request("skills/list", {"cwds": [workspace], "forceReload": True, "perCwdExtraUserRoots": [{"cwd": workspace, "extraUserRoots": [str(Path.home() / ".codex/skills")]}]})
        self.skill_paths = {skill["name"]: skill.get("path") for entry in skills.get("data", []) for skill in entry.get("skills", []) if skill.get("enabled", True)}
        self.health["skills"] = [skill["name"] for entry in skills.get("data", []) for skill in entry.get("skills", []) if skill.get("enabled", True)]
        self.heartbeat()

    def heartbeat(self):
        self.last_heartbeat = time.monotonic()
        return self.api("heartbeat", self.health)

    def update(self, state="running", **data):
        if self.current:
            response = self.api("runs/" + self.current["id"] + "/event", {"state": state, "thread_id": self.current.get("thread_id"), "turn_id": self.current.get("turn_id"), "progress": self.progress[-50:], **data})
            if response.get("cancel"):
                self.interrupt()

    def interrupt(self):
        if self.current.get("turn_id"):
            self.server.send({"id": "interrupt-" + self.current["id"], "method": "turn/interrupt", "params": {"threadId": self.current["thread_id"], "turnId": self.current["turn_id"]}})
        self.pending = None
        self.update("cancelled")
        self.finished = True

    def tick(self):
        now = time.monotonic()
        if now - self.last_heartbeat > 20:
            self.heartbeat()
        if not self.current or self.finished:
            return
        if now - self.last_control > 2:
            self.last_control = now
            control = self.api("runs/" + self.current["id"] + "/control")
            if control["state"] == "cancelling":
                self.cancel_requested = True
                if self.current.get("turn_id"):
                    self.interrupt()
                return
            if self.pending and control.get("response"):
                answer = control["response"]
                if answer.get("request_id") == self.pending["id"]:
                    result = answer.get("result", {})
                    if result.get("permissions") == []:
                        result["permissions"] = {}
                    if result.get("answers") == []:
                        result["answers"] = {}
                    if self.pending["method"] == "item/permissions/requestApproval":
                        filesystem = result.get("permissions", {}).get("fileSystem", {})
                        writes = list(filesystem.get("write", []))
                        for entry in filesystem.get("entries", []):
                            if entry.get("access") == "write":
                                writes.append(entry.get("path", {}).get("path", "/"))
                        workspace = Path(self.current["workspace"]).resolve()
                        if any(workspace not in Path(path).resolve().parents for path in writes):
                            result = {"permissions": {}, "scope": "turn", "strictAutoReview": True}
                    if self.pending["method"] == "item/fileChange/requestApproval":
                        result = {"decision": "decline"}
                    self.server.send({"id": self.pending["id"], "result": result})
                    self.api("runs/" + self.current["id"] + "/acknowledge", {"request_id": self.pending["id"]})
                    self.pending = None
        if now - self.last_flush > 1 and self.progress_dirty and not self.pending:
            self.last_flush = now
            self.update()
            self.progress_dirty = False

    def event(self, message):
        method = message.get("method", "")
        parameters = message.get("params", {})
        self.progress_dirty = True
        if not self.current:
            if "id" in message:
                self.server.send({"id": message["id"], "error": {"code": -32601, "message": "No user-started run is active."}})
            return
        if parameters.get("threadId") and self.current.get("thread_id") and parameters["threadId"] != self.current["thread_id"]:
            return
        if "id" in message:
            if method not in ["item/commandExecution/requestApproval", "item/fileChange/requestApproval", "item/permissions/requestApproval", "item/tool/requestUserInput", "tool/requestUserInput"]:
                self.server.send({"id": message["id"], "error": {"code": -32601, "message": "Unsupported request; use the native Codex handoff."}})
                return
            self.pending = {"id": message["id"], "method": method, "params": redact(parameters)}
            self.update("waiting", pending_request=self.pending)
        elif method == "serverRequest/resolved":
            if self.pending and parameters.get("requestId") == self.pending["id"]:
                self.pending = None
                self.update("running", pending_request=None)
        elif method == "turn/started":
            self.current["turn_id"] = parameters.get("turn", {}).get("id")
        elif method == "item/agentMessage/delta":
            self.result += parameters.get("delta", "")
        elif method == "item/completed":
            item = parameters.get("item", {})
            if item.get("type") == "agentMessage" and item.get("phase") != "commentary":
                self.result = item.get("text", self.result)
            elif item.get("type"):
                self.progress.append(str(redact(item.get("text") or item.get("command") or item.get("type")))[:2000])
        elif method == "thread/tokenUsage/updated":
            usage = parameters.get("tokenUsage", {}).get("total", {})
            if usage:
                self.progress = [entry for entry in self.progress if not entry.startswith("[tokens:thread]")]
                self.progress.append("[tokens:thread] input=" + str(usage.get("inputTokens", 0)) + "; cached=" + str(usage.get("cachedInputTokens", 0)) + "; output=" + str(usage.get("outputTokens", 0)))
        elif method == "turn/completed":
            turn = parameters.get("turn", {})
            state = "completed" if turn.get("status") == "completed" else ("cancelled" if turn.get("status") == "interrupted" else "failed")
            self.update(state, result=self.result, pending_request=None, error=str(redact(turn.get("error")))[:2000] if turn.get("error") else None)
            self.finished = True
        elif method == "error":
            self.progress.append(str(redact(parameters.get("error", {}).get("message", "Agent error")))[:2000])

    def run(self, task):
        self.current = task
        self.progress, self.result, self.pending = [], "", None
        self.finished = False
        self.cancel_requested = False
        self.server.tick = self.tick
        try:
            limit = 56000 if task["purpose"] == "ticket_analysis" else (32000 if task["purpose"] == "daily_summary" else 160000)
            if len(task["prompt"].encode("utf-8")) > limit:
                raise RuntimeError("AI_CONTEXT_BUDGET: narrow the task; no model request was made.")
            self.discover(task["workspace"])
            if not any(model["id"] == task["model"] for model in self.health["models"]):
                raise RuntimeError("The saved model is unavailable. Choose a model explicitly; no fallback was used.")
            inputs = [{"type": "text", "text": task["prompt"]}]
            if task["purpose"] == "investigation":
                skill_path = self.skill_paths.get("qa-ticket")
                if not skill_path:
                    raise RuntimeError("The qa-ticket skill is unavailable in the selected workspace. Use the native handoff.")
                inputs[0]["text"] = "$qa-ticket\nCurrent dashboard run ID: " + task["id"] + ". Include this as run_id when saving findings through the local callback.\n" + inputs[0]["text"]
                inputs.append({"type": "skill", "name": "qa-ticket", "path": skill_path})
            elif self.skill_paths.get("product-desk-ai"):
                inputs.append({"type": "skill", "name": "product-desk-ai", "path": self.skill_paths["product-desk-ai"]})
            restrictions = self.server.restrictions if task["purpose"] == "investigation" else {key.rsplit(".", 1)[0] + ".enabled": False for key in self.server.restrictions}
            parameters = {"model": task["model"], "cwd": task["workspace"], "approvalPolicy": "on-request", "sandbox": "read-only", "config": restrictions}
            if task.get("thread_id"):
                thread = self.server.request("thread/resume", {**parameters, "threadId": task["thread_id"]})
            else:
                thread = self.server.request("thread/start", parameters)
            if thread["thread"].get("status", {}).get("type") == "active" or any(turn.get("status") == "inProgress" for turn in thread["thread"].get("turns", [])):
                raise RuntimeError("The saved conversation still has an active turn. Reconcile or stop it in Codex before continuing.")
            task["thread_id"] = thread["thread"]["id"]
            if task["purpose"] == "investigation":
                status = self.server.request("mcpServerStatus/list", {"threadId": task["thread_id"], "limit": 100, "detail": "toolsAndAuthOnly"})
                self.progress.append("MCP capability discovery: " + ", ".join(server.get("name", "Unknown") + " (" + str(len(server.get("tools", {}))) + " tools)" for server in status.get("data", [])))
            if self.cancel_requested:
                self.update("cancelled")
                return
            turn_parameters = {"threadId": task["thread_id"], "input": inputs, "model": task["model"], "approvalPolicy": "on-request", "sandboxPolicy": {"type": "readOnly"}}
            effort = "medium" if task["purpose"] == "investigation" else "low"
            if effort in getattr(self, "model_efforts", {}).get(task["model"], []):
                turn_parameters["effort"] = effort
            turn = self.server.request("turn/start", turn_parameters)
            task["turn_id"] = turn["turn"]["id"]
            if self.cancel_requested:
                self.interrupt()
                return
            self.update()
            while not self.finished:
                self.server.pump()
        except Exception as error:
            self.update("interrupted", error=str(redact(str(error)))[:2000], result=self.result)
        finally:
            self.server.tick = lambda: None
            self.current = None


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--url", default="http://127.0.0.1:8096")
    parser.add_argument("--probe", action="store_true")
    arguments = parser.parse_args()
    executable = shutil.which("codex")
    if not executable:
        candidates = [Path("/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"), Path("/Applications/Codex.app/Contents/Resources/codex")]
        executable = next((str(path) for path in candidates if path.is_file()), None)
    if not executable:
        raise RuntimeError("Codex CLI is unavailable. Native handoff remains available.")
    companion = Companion(arguments.url, executable)
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    try:
        companion.health["mode"] = "probe" if arguments.probe else "service"
        companion.discover()
        if arguments.probe:
            print("Companion protocol, account state, model discovery and skill discovery checked. No agent turn started.")
            return
        while True:
            if time.monotonic() - companion.last_heartbeat > 20:
                companion.heartbeat()
            task = companion.api("next").get("run")
            if task:
                companion.run(task)
            else:
                time.sleep(2)
    finally:
        if not arguments.probe:
            try:
                companion.health["mode"] = "stopped"
                companion.heartbeat()
            except (RuntimeError, OSError, URLError):
                pass
        companion.server.close()


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, OSError, URLError) as error:
        print(str(redact(str(error))), file=sys.stderr)
        sys.exit(1)
