# Ace 1.45.2

These files are unmodified copies from the npm registry package `ace-builds@1.45.2`.
JavaScript comes from `src-min-noconflict/` and `LICENSE` from the package root.
The SHA-512 integrity value below covers the entire npm tarball.

To reproduce the distribution, run this with Python 3 in an empty directory.

```python
import base64, hashlib, io, tarfile, urllib.request

url = "https://registry.npmjs.org/ace-builds/-/ace-builds-1.45.2.tgz"
integrity = "sha512-a0IADaETGBnBW5CIkniUJn7F+NyTuHWKqlv1A8FXaMmFflJsMGnU3TzkiyslInqIZ3odfcVKOdXBGIKBefzFDA=="
with urllib.request.urlopen(url, timeout=30) as response:
    data = response.read()
if "sha512-" + base64.b64encode(hashlib.sha512(data).digest()).decode() != integrity:
    raise SystemExit("Ace tarball integrity mismatch")

files = ["ace.js", "theme-tomorrow_night.js", "ext-language_tools.js", "ext-searchbox.js"]
files += [f"mode-{mode}.js" for mode in "csharp json xml markdown ini yaml sh".split()]
with tarfile.open(fileobj=io.BytesIO(data), mode="r:gz") as archive:
    for name in files + ["LICENSE"]:
        folder = "package/" if name == "LICENSE" else "package/src-min-noconflict/"
        with open(name, "xb") as out:
            out.write(archive.extractfile(folder + name).read())
```

Load `ace.js` then `ext-language_tools.js` from `/js/ace/`. Ace resolves the theme,
modes and search box beside `ace.js`. C# needs only core and `mode-csharp.js`.
Set `useWorker: false` on each session before selecting its mode. Keep
`enableSnippets: false`. For basic and live completion without a snippet completer,
set `editor.completers = [tools.textCompleter, tools.keyWordCompleter]` with
`tools = ace.require("ace/ext/language_tools")`. No npm runtime is required.
