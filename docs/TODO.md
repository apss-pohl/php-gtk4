# TODO

What is still open. Decisions live in docs/DESIGN.md, what shipped in `CHANGELOG.md` and the git
history; an item leaves this file when it is done or decided against, it is not ticked.

## Open work

- **File the `gtk_entry_set_extra_menu(entry, NULL)` report upstream.** Written and verified
  against GTK `main`; filing it needs an account on gitlab.gnome.org. Nothing to fix here - the
  complaint is spurious and the whole trail (the commit that lost the NULL check, why, and the
  sibling setters that kept it) is in the pin comment in `tests/robustness-criticals.txt`.
- **File the GDK Win32 modal-list report upstream.** `gdksurface-win32.c`: `_gdk_push_modal_window()`
  prepends the surface on every `modal = TRUE`, nothing pops it on `FALSE`, and
  `_gdk_remove_modal_window()` at destroy deletes one link - so two writes leave a freed surface
  in the list, and the next `WM_ACTIVATE` walks it (`_gdk_modal_blocked()`): an access violation in
  whatever window comes next. Read on the `gtk-4-14` branch on 2026-09-11, hit by the robustness
  sweep on gvsbuild's GTK 4.22. Until it is fixed upstream `GdkToplevel::set_modal()` and the
  `modal` property stay in `gen/skip.txt` (`GtkWindow::set_modal()` writes once per change and is
  the API); re-expose them behind a runtime version check once a release carries the fix.
- **The sweep excuses that work could still close** (`GtkInstancesTest::SKIP_BUDGET` counts all of
  them; the rest are for good - only GDK makes touch, pad and grab-broken events, only a WebDriver client an
  automation session):
  - `WebKitAuthenticationRequest`: a 401 from an HTTP server the suite runs itself on `localhost`
    (`stream_socket_server()` + `GLib::io_add_watch()`), the way `captured()` already serves pages.
  - `WebKitITPFirstParty` / `WebKitITPThirdParty`: the same server on two origins, one embedding the
    other, to give the ITP summary third-party traffic.
  - `GtkPrintSetup`: what a print dialog hands out once the user answers it; needs the dialog driven
    by XTEST input like `tests/XInput.php` drives the choosers. Tried on 2026-12-30 (GTK 4.18, Xvfb,
    `gtk-print-backends=file` in `settings.ini`): the dialog opens with "Print to File", but about
    15 s later the process stops dispatching its main loop, with or without input, and `setup()`
    never calls back. Find out what GTK waits for there first.

## Keep (verified good, do not "clean up")

Namespace `Gtk4\`; PHP class == GType name + registry; toggle-ref hold + qdata identity;
GValue-array GClosure marshaller; single GValue bridge; catch → leave scope → report; `ci.sh`
stages; ASan/UBSan/LSan + valgrind + gcov; `EveryClassTest`/`ExampleTest`; PHP 8.5/8.6 × NTS/ZTS
on GTK 4.14 (Linux) and the pinned gvsbuild GTK (Windows); C++20.
