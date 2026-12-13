"""Exercise a disposable FreeScout instance over HTTPS as a read-only MCP client."""

import argparse
import base64
import hashlib
import json
import secrets
import ssl
from html.parser import HTMLParser
from http.cookiejar import CookieJar
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import (
    HTTPCookieProcessor,
    HTTPRedirectHandler,
    HTTPSHandler,
    Request,
    build_opener,
)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class HiddenInputs(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.fields = {}
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == "input" and attributes.get("type") == "hidden" and "name" in attributes:
            self.fields[attributes["name"]] = attributes.get("value", "")


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("certificate")
    parser.add_argument("email")
    parser.add_argument("password")
    args = parser.parse_args()
    resource = args.origin + "/mcp"
    client = build_opener(
        NoRedirect(),
        HTTPCookieProcessor(CookieJar()),
        HTTPSHandler(context=ssl.create_default_context(cafile=args.certificate)),
    )

    def request(url, expected=200, *, form=None, payload=None, headers=None):
        data = None
        headers = dict(headers or {})
        if form is not None:
            data = urlencode(form).encode()
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        if payload is not None:
            data = json.dumps(payload).encode()
            headers["Content-Type"] = "application/json"
        try:
            response = client.open(Request(url, data, headers), timeout=15)
        except HTTPError as error:
            response = error
        with response:
            require(
                response.status == expected,
                f"{urlsplit(url).path}: expected HTTP {expected}, got {response.status}",
            )
            return response.headers, response.read()

    print("Discovering OAuth endpoints", flush=True)
    metadata = json.loads(request(args.origin + "/.well-known/oauth-protected-resource/mcp")[1])
    require(metadata["resource"] == resource, "Unexpected protected resource")
    require(metadata["authorization_servers"] == [resource], "Unexpected authorization server")
    server = json.loads(request(args.origin + "/.well-known/oauth-authorization-server/mcp")[1])
    for key, path in (
        ("registration_endpoint", "/register"),
        ("authorization_endpoint", "/authorize"),
        ("token_endpoint", "/token"),
    ):
        require(server[key] == resource + "/oauth" + path, f"Unexpected {key}")

    callback = "http://127.0.0.1:8765/callback"
    scope = "freescout:read"
    registration = json.loads(request(server["registration_endpoint"], 201, payload={
        "client_name": "CI smoke test", "redirect_uris": [callback], "scope": scope,
    })[1])

    print("Signing in and approving read-only access", flush=True)
    login_url = args.origin + "/login"
    login = HiddenInputs(request(login_url)[1].decode())
    request(login_url, 302, form={
        "_token": login.fields["_token"], "email": args.email, "password": args.password,
    })
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    state = secrets.token_urlsafe(24)
    authorization_url = server["authorization_endpoint"]
    consent = HiddenInputs(request(authorization_url + "?" + urlencode({
        "client_id": registration["client_id"], "redirect_uri": callback,
        "response_type": "code", "scope": scope, "state": state,
        "code_challenge": challenge, "code_challenge_method": "S256", "resource": resource,
    }))[1].decode())
    headers, _ = request(authorization_url, 303, form={
        "_token": consent.fields["_token"], "nonce": consent.fields["nonce"], "decision": "allow",
    })
    redirect = urlsplit(headers["Location"])
    require(redirect._replace(query="").geturl() == callback, "Unexpected OAuth callback URL")
    parameters = parse_qs(redirect.query)
    require(parameters.get("state") == [state], "OAuth state did not round-trip")
    require(parameters.get("iss") == [resource], "Unexpected OAuth issuer")
    tokens = json.loads(request(server["token_endpoint"], form={
        "grant_type": "authorization_code", "client_id": registration["client_id"],
        "code": parameters["code"][0], "code_verifier": verifier,
        "redirect_uri": callback, "resource": resource,
    })[1])
    require(tokens["scope"] == scope, "Expected a read-only access token")

    print("Initializing MCP and listing mailboxes", flush=True)
    protocol_version = "2025-11-25"
    headers = {
        "Authorization": "Bearer " + tokens["access_token"],
        "Accept": "application/json, text/event-stream",
        "MCP-Protocol-Version": protocol_version,
    }

    def rpc(method, params, request_id=None):
        message = {"jsonrpc": "2.0", "method": method, "params": params}
        if request_id is None:
            request(resource, 202, payload=message, headers=headers)
            return None
        message["id"] = request_id
        response = json.loads(request(resource, payload=message, headers=headers)[1])
        require(response.get("id") == request_id and "result" in response, f"{method} failed")
        require(not response["result"].get("isError"), f"{method} returned a tool error")
        return response["result"]

    initialized = rpc("initialize", {
        "protocolVersion": protocol_version, "capabilities": {},
        "clientInfo": {"name": "FreeScout MCP smoke test", "version": "1.0.0"},
    }, 1)
    require(initialized["protocolVersion"] == protocol_version, "Unexpected MCP protocol version")
    rpc("notifications/initialized", {})
    result = rpc("tools/call", {"name": "list_mailboxes", "arguments": {}}, 2)
    mailboxes = result["structuredContent"]["mailboxes"]
    require(len(mailboxes) == 1, "Expected exactly one test mailbox")
    require(mailboxes[0]["name"] == "CI Smoke Mailbox", "Expected the seeded mailbox")

    tools = {tool["name"] for tool in rpc("tools/list", {}, 3)["tools"]}
    require("list_customer_conversations" in tools, "Missing customer lookup")
    require("draft_conversation" not in tools, "Read-only token exposed outbound drafts")
    for request_id, (name, arguments) in enumerate((
        ("list_conversations", {"mailbox_id": mailboxes[0]["id"], "query": "invoice", "folder": "mine"}),
        ("list_customer_conversations", {"customer_email": "alex@example.test"}),
    ), start=4):
        result = rpc("tools/call", {"name": name, "arguments": arguments}, request_id)
        require(result["structuredContent"]["conversations"] == [], "Expected an empty mailbox")
    print("FreeScout MCP smoke test passed", flush=True)


if __name__ == "__main__":
    main()
