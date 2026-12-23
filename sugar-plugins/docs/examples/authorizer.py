#!/usr/bin/env python3
"""An authorizer that reads people from a JSON file: one request in, one answer out.

people.json:  {"jane@example.com": {"id": "42", "label": "Jane", "grants": ["role:staff"]}}
"""
import json
import sys

request = json.load(sys.stdin)
with open(sys.argv[1], encoding="utf-8") as file:
    people = json.load(file)

person = people.get(request["email"])
if request["version"] != 1 or person is None:
    answer = {"version": 1, "allowed": False}
else:
    account = {"id": person["id"], "label": person["label"]}
    answer = {"version": 1, "allowed": True, "account": account, "grants": person["grants"]}

# Anything that goes wrong above ends with an exit status other than 0, which refuses.
json.dump(answer, sys.stdout)
