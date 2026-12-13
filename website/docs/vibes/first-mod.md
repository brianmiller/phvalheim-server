# Make your first Vibe

**An idea → a build → a package → your test world.** Hugin's Vibes is a mod workshop inside PhValheim. You describe the change, Hugin writes the C#, and you decide when to try it in a world.

[Watch the short tour](tour.md){ .md-button }

## Before you start

- Configure an AI provider under **Server Settings → AI Setup**. Choose a coding model with tool support; compatible hosted and self-hosted models work.
- Create at least one world with installed Valheim dedicated-server files.
- Open **Tools → Hugin's Vibes** and follow setup. Approve the separate Build Pak download and prepare the local game libraries when prompted.

The workbench shows disk requirements and setup progress. [What the Build Pak does →](setup.md)

## 1. Give Hugin a small, clear idea

Click **+ New Vibe**. Name the mod and describe one behavior you'd like to change.

> Make a small stamina tweak. Add a configurable stamina regeneration multiplier, default it to 1, and explain how to test it.

Choose a provider/model if needed. Keep the first request narrow so you can tell whether it works.

![Starter ideas in Hugin's Vibes](../assets/vibes-start.png)

## 2. Follow the work

The **Vibe** conversation shows Hugin's response. **Forge** shows tool calls and results. Use **Code** to inspect files and **Build** to read compiler diagnostics.

If a build fails, ask Hugin to address the reported error. A successful build is your next checkpoint; the in-game test comes later.

Each Vibe has its own local Git repository, conversations and project notes. Write lasting decisions in **Project Notes** so Hugin can use them in later turns.

!!! note "Code panel development preview"
    These features are unavailable in stable 2.63.

    1. **Open a file.** Browse **Files**, press `Ctrl/Cmd+P` for quick open, or search for text across the project. Switch tabs without losing edits or undo history. Resize the panes or choose **Focus** for more room.
    2. **Edit in Code.** The self-hosted Ace editor supports files up to 512 KiB, syntax highlighting and **Find/Replace**. Completions are basic and don’t include semantic IntelliSense.
    3. **Ask Hugin.** Press `Ctrl/Cmd+K` to open Hugin. Choose **Explain**, **Fix**, **Refactor** or **Edit**, enter instructions and submit. Your project’s provider receives the selected text or, if nothing is selected, the whole file (32 KiB maximum either way). It also receives file details, your instructions and diagnostics for the active file. Hugin uses no tools here.
    4. **Review and save.** Review the proposed change, then discard it or accept it into the editor buffer. Accepting leaves the file unsaved. Press `Ctrl/Cmd+S` to **Save & commit**. If the file changed on disk, the editor refuses the save. Copy your unsaved work before reopening the file.
    5. **Check your changes.** Rebuild to refresh **Problems**, which shows diagnostics from the last build.

## 3. Package it

Open **Package** and click **Package**. Watch the job's status and result. When it succeeds, the download links provide the payload ZIPs.

The package contains the plugin and catalogue metadata. Game and framework reference DLLs are excluded. [Packaging and sharing →](publishing.md)

## 4. Add it to your local catalogue

Click **Publish to Catalogue**. The built version becomes available in your server's **Hugin's Vibes** catalogue, beside Thunderstore and Hexium.

You do not need a hosted repository or catalogue account for this step.

## 5. Try it in a world

1. Open a **modded test world's Mods list**.
2. Enable the **Hugin's Vibes** filter and select your mod.
3. Save the selection and **Update** that world.
4. Sync with the PhValheim client, join, and check the behavior you asked for.

Publishing never silently installs a mod into a running world. You apply it through the same mod workflow as any other package.

## Make the next version

Return to the Vibe and describe what you learned. Ask for the next change, build, package, publish, and update your test world again. Keep changes small enough to check in game.

[Bring an existing GitHub or GitLab project →](source-control.md)
