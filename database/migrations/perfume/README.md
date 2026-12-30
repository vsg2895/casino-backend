# Orphaned on 2026-12-30 — kept on purpose

Big Glow Day (the perfume store) was removed from this platform on 2026-12-30:
`app/Perfume`, `routes/perfume.php`, `config/perfume.php`, its tests, its
seeder, the admin section under `admin/src/perfume` and the storefront at
`sites/bigglowday` are all gone, and `PerfumeServiceProvider` — the only thing
that ever called `loadMigrationsFrom()` on this folder — went with them.

**The twenty `perfume_*` tables were deliberately NOT dropped.** They still hold
real orders, products and subscribers, and a `down()` would not bring that data
back. These files stay as the only remaining record of what those tables look
like.

So this folder is inert: nothing loads it, `migrate` will not run it, and
`migrate:status` will not list it. The rows in the `migrations` table naming
these files are also still there, which is harmless — Laravel never re-reads a
migration it has already run.

Deleting this folder would not touch the database. Dropping the tables is a
separate, irreversible decision nobody has taken.
