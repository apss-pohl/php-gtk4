// A WebKitDownload that is over - done, failed or cancelled - is one WebKit (found on 2.54) still
// hands cancel() to: in a later main loop iteration it reads what the finished download freed, and
// the process ends with SIGSEGV (SequenceSweepTest found it: cancel() twice). WebKit keeps whether a
// download is over private, so this binding marks it: emission hooks on ::failed and ::finished,
// installed in MINIT before any download can run, and cancel() itself. cancel() refuses a marked
// download.

#include "classes.h"

namespace {

// qdata key: set on a download once it failed or finished (the hooks) or was cancelled (cancel()).
GQuark download_over_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-download-over");
  return quark;
}

// Marks a download as over: cancel() on it from now on is refused.
void mark_download_over(WebKitDownload *download) {
  // NOLINTNEXTLINE(performance-no-int-to-ptr) GINT_TO_POINTER() is how GLib tags qdata
  g_object_set_qdata(G_OBJECT(download), download_over_quark(), GINT_TO_POINTER(1));
}

// Whether the download failed, finished or was cancelled (see mark_download_over()).
bool download_is_over(WebKitDownload *download) {
  return g_object_get_qdata(G_OBJECT(download), download_over_quark()) != nullptr;
}

// Emission hook of ::failed and ::finished, run before their handlers: ::failed comes first, and a
// cancel() in its handler crashed as well. It sees every download, also one PHP holds no handle on
// yet; the mark is on the GObject, so a handle PHP gets afterwards finds it.
gboolean on_download_over(GSignalInvocationHint * /*hint*/, guint /*n_values*/,
                          const GValue *values, gpointer /*data*/) {
  mark_download_over(WEBKIT_DOWNLOAD(g_value_get_object(&values[0])));
  return TRUE;  // stay installed
}

// A hook download_over_minit() installed, for MSHUTDOWN to take off again.
struct OverHook {
  const char *signal;
  guint id;
  gulong hook;
};
OverHook over_hooks[] = {{.signal = "failed", .id = 0, .hook = 0},
                         {.signal = "finished", .id = 0, .hook = 0}};

}  // namespace

namespace phpgtk {

// MINIT: the class is initialized here (that needs no display), so its signals exist to hook.
void download_over_minit() {
  g_type_class_ref(WEBKIT_TYPE_DOWNLOAD);
  for (OverHook &h : over_hooks) {
    h.id = g_signal_lookup(h.signal, WEBKIT_TYPE_DOWNLOAD);
    h.hook = g_signal_add_emission_hook(h.id, 0, on_download_over, nullptr, nullptr);
  }
}

// MSHUTDOWN: the hooks off again, as GtkLabel's dispose is, should pin_module() not have pinned
// this module.
void download_over_mshutdown() {
  for (OverHook &h : over_hooks) {
    if (h.hook != 0) g_signal_remove_emission_hook(h.id, h.hook);
    h.hook = 0;
  }
  if (auto *klass = g_type_class_peek(WEBKIT_TYPE_DOWNLOAD)) g_type_class_unref(klass);
}

}  // namespace phpgtk
