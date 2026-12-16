import json
import re
import subprocess
import sys
import tomllib


def git(*args):
    return subprocess.check_output(["git", *args])


def blob(ref, path):
    if not git("ls-tree", "-z", ref, "--", f":(literal){path}"):
        return None
    return git("show", f"{ref}:{path}")


def ownership(base):
    config = blob(base, "bumpthis.toml")
    if config is None:
        # The migration PR still targets the release-please tree.
        return {"CHANGELOG.md", ".release-please-manifest.json"}, [("package.json", "$.version")]

    config = tomllib.loads(config.decode())
    changelogs = set(config.get("changelog-files", {".": "CHANGELOG.md"}).values())
    fields = []
    for entry in config.get("version-files", []):
        key = entry.get("key", "")
        if entry["updater"] != "json" or not re.fullmatch(r"\$(\.[\w-]+)+", key):
            raise ValueError(f"Unsupported bumpthis version field in {entry['path']}: {key}")
        fields.append((entry["path"], key))
    return changelogs, fields


def field(contents, key):
    value = json.loads(contents)
    for part in key[2:].split("."):
        value = value[part]
    return value


def main(base, merged):
    changelogs, fields = ownership(base)
    errors = []
    for path in sorted(changelogs):
        if blob(base, path) != blob(merged, path):
            errors.append(f"{path} is maintained by the release workflow.")
    for path, key in fields:
        before, after = blob(base, path), blob(merged, path)
        if before == after:
            continue
        try:
            if field(before, key) == field(after, key):
                continue
        except (KeyError, ValueError, TypeError):
            pass
        errors.append(f"{path} at {key} is maintained by the release workflow.")
    for error in errors:
        print(error)
    return bool(errors)


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:]))
