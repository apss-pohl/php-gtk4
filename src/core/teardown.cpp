#include "teardown.h"

#include "callback.h"
#include "error.h"
#include "globals.h"
#include "gsignal.h"
#include "object.h"

#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace phpgtk {

namespace {
using Handler = TrackedHandler;
using Notified = TrackedNotified;
// Live closures created by connect(), keyed by the GClosure (module globals).
std::unordered_map<GClosure *, Handler> &closures() {
  return GTK4_G(closures);
}
// Ids of armed GLib sources created from PHP callables.
std::unordered_set<guint> &sources() {
  return GTK4_G(sources);
}
// Notified-scope callables, keyed by their Callback pointer.
std::unordered_map<gpointer, Notified> &notified() {
  return GTK4_G(notified);
}
}  // namespace

// Called by connect(): remember a closure until its finalize notifier untracks it.
void teardown_track_closure(GClosure *closure, GObject *instance, gulong handler_id) {
  closures()[closure] = {.instance = instance, .id = handler_id};
}

// Called by the closure finalize notifier.
void teardown_untrack_closure(GClosure *closure) {
  closures().erase(closure);
}

// Called for a closure finalized on another thread (core/gsignal) once its thread reaps it: only
// if no newer closure took its address meanwhile - GLib never hands out a handler id twice.
void teardown_untrack_closure(GClosure *closure, gulong handler_id) {
  const auto it = closures().find(closure);
  if (it != closures().end() && it->second.id == handler_id) closures().erase(it);
}

// Called by GLib::idle_add()/timeout_add().
void teardown_track_source(guint source_id) {
  sources().insert(source_id);
}

// Called by the source destroy notify.
void teardown_untrack_source(guint source_id) {
  sources().erase(source_id);
}

// Called by the installing method (set_draw_func, set_filter_func, ...).
void teardown_track_notified(gpointer key, GObject *owner, void (*clear)(GObject *)) {
  notified()[key] = {.owner = owner, .clear = clear, .clear_keyed = nullptr};
}

// As teardown_track_notified() for an owner with several callables (see teardown.h).
void teardown_track_notified_keyed(gpointer key, GObject *owner,
                                   void (*clear)(GObject *, gpointer)) {
  notified()[key] = {.owner = owner, .clear = nullptr, .clear_keyed = clear};
}

// Called by the callable's destroy notify.
void teardown_untrack_notified(gpointer key) {
  notified().erase(key);
}

// RSHUTDOWN: disconnect every live handler, destroy every armed source, clear every
// notified callable and release every toggle hold while Zend is up. Every entry's pointer is valid
// as long as the entry exists (finalizing the instance/owner runs the finalize/destroy notify,
// which untracks), so each step takes the *current* first entry rather than iterating a snapshot:
// one disconnect/clear may finalize other tracked objects and remove their entries too.
void teardown_request() {
  closure_reap_orphans();  // an orphan's instance is gone: its entry must not reach the loop
  while (!closures().empty()) {
    const auto [closure, h] = *closures().begin();
    closures().erase(closure);  // in case the disconnect does not finalize it right away
    if (h.instance == nullptr) {
      // Connected by GTK itself (a GtkBuilder <signal>): no handler id, so invalidating the
      // closure is the disconnect, and the callable is released here rather than in a finalize
      // that may only come after Zend is gone.
      g_closure_ref(closure);
      g_closure_invalidate(closure);
      php_closure_release(closure);
      g_closure_unref(closure);
    } else if (g_signal_handler_is_connected(h.instance, h.id)) {
      g_signal_handler_disconnect(h.instance, h.id);
    }
  }
  while (!sources().empty()) {
    const guint id = *sources().begin();
    sources().erase(id);
    GSource *source = g_main_context_find_source_by_id(nullptr, id);
    if (source != nullptr) g_source_destroy(source);  // runs the destroy notify
  }
  while (!notified().empty()) {
    const auto [key, n] = *notified().begin();
    notified().erase(key);
    if (n.clear_keyed != nullptr) {
      n.clear_keyed(n.owner, key);  // runs (or defers) the destroy notify
    } else {
      n.clear(n.owner);  // runs the destroy notify
    }
  }
  object_release_holds();  // may free handles -> finalize GObjects -> more destroy notifies
  callback_drain();
  // A __destruct that threw during the above: nothing is left to rethrow to, report it.
  if (EG(exception) != nullptr) {
    set_exception_mode(ExceptionMode::Log);
    report_pending_exception("request shutdown");
  }
}

}  // namespace phpgtk
