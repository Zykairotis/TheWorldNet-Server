-- Additive metadata for episode/import writers. NULL means unknown; do not invent values.
ALTER TABLE public.memory_summary ADD COLUMN IF NOT EXISTS location text;
ALTER TABLE public.memory_summary ADD COLUMN IF NOT EXISTS importance real;
ALTER TABLE public.memory_summary ADD COLUMN IF NOT EXISTS emotion_score real;
CREATE TABLE IF NOT EXISTS public.twn_actor_alias (
    alias text PRIMARY KEY CHECK (alias = lower(alias)),
    canonical_name text NOT NULL,
    refid text,
    plugin text
);
