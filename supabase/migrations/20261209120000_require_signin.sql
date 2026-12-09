-- Require a signed-in Supabase user. Safe to run more than once.
-- Run after 20261121000000_init_schema.sql and 20261209100000_battle.sql.
--
-- The anon key can still start Google sign-in. It can no longer read the
-- study tables, submit quiz scores, or call the battle functions. Those need
-- the signed-in user's access token (role authenticated).

revoke select on public.fanwen, public.vocab, public.practice_questions from anon;
revoke select (id, year, paper, part, question_no, type, genre, prompt, has_material, has_image)
  on public.writing_questions from anon;
revoke insert (kind, fanwen_code, category, score, total, nickname) on public.quiz_attempts from anon;

grant select on public.fanwen, public.vocab, public.practice_questions to authenticated;
grant select (id, year, paper, part, question_no, type, genre, prompt, has_material, has_image)
  on public.writing_questions to authenticated;
grant insert (kind, fanwen_code, category, score, total, nickname) on public.quiz_attempts to authenticated;

drop policy if exists "Public read" on public.fanwen;
drop policy if exists "Signed-in read" on public.fanwen;
create policy "Signed-in read" on public.fanwen for select to authenticated using (true);

drop policy if exists "Public read" on public.vocab;
drop policy if exists "Signed-in read" on public.vocab;
create policy "Signed-in read" on public.vocab for select to authenticated using (true);

drop policy if exists "Public read" on public.practice_questions;
drop policy if exists "Signed-in read" on public.practice_questions;
create policy "Signed-in read" on public.practice_questions for select to authenticated using (true);

drop policy if exists "Public read" on public.writing_questions;
drop policy if exists "Signed-in read" on public.writing_questions;
create policy "Signed-in read" on public.writing_questions for select to authenticated using (true);

drop policy if exists "Students can submit attempts" on public.quiz_attempts;
drop policy if exists "Signed-in submit attempts" on public.quiz_attempts;
create policy "Signed-in submit attempts" on public.quiz_attempts
  for insert to authenticated with check (true);

revoke execute on function public.battle_create_room(text, text) from anon;
revoke execute on function public.battle_join(text, text, text) from anon;
revoke execute on function public.battle_ping(text) from anon;
revoke execute on function public.battle_set_fanwen(text, text[]) from anon;
revoke execute on function public.battle_begin(text, jsonb) from anon;
revoke execute on function public.battle_submit(text, integer) from anon;
revoke execute on function public.battle_open_key(text) from anon;
revoke execute on function public.battle_reveal(text, jsonb) from anon;
revoke execute on function public.battle_next(text) from anon;
revoke execute on function public.battle_close(text) from anon;
revoke execute on function public.battle_state(text, text) from anon;

grant execute on function public.battle_create_room(text, text) to authenticated;
grant execute on function public.battle_join(text, text, text) to authenticated;
grant execute on function public.battle_ping(text) to authenticated;
grant execute on function public.battle_set_fanwen(text, text[]) to authenticated;
grant execute on function public.battle_begin(text, jsonb) to authenticated;
grant execute on function public.battle_submit(text, integer) to authenticated;
grant execute on function public.battle_open_key(text) to authenticated;
grant execute on function public.battle_reveal(text, jsonb) to authenticated;
grant execute on function public.battle_next(text) to authenticated;
grant execute on function public.battle_close(text) to authenticated;
grant execute on function public.battle_state(text, text) to authenticated;
