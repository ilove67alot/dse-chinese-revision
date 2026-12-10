-- Undo 20261209120000_require_signin.sql. Safe to run more than once,
-- including on a database that never ran that file.
--
-- The anon key can read the study tables, insert quiz_attempts, and call
-- the battle functions. No signed-in user is required. Visitors still cannot
-- write the study tables or read quiz_attempts.

grant select on public.fanwen, public.vocab, public.practice_questions to anon;
grant select (id, year, paper, part, question_no, type, genre, prompt, has_material, has_image)
  on public.writing_questions to anon;
grant insert (kind, fanwen_code, category, score, total, nickname) on public.quiz_attempts to anon;

drop policy if exists "Signed-in read" on public.fanwen;
drop policy if exists "Public read" on public.fanwen;
create policy "Public read" on public.fanwen for select to anon, authenticated using (true);

drop policy if exists "Signed-in read" on public.vocab;
drop policy if exists "Public read" on public.vocab;
create policy "Public read" on public.vocab for select to anon, authenticated using (true);

drop policy if exists "Signed-in read" on public.practice_questions;
drop policy if exists "Public read" on public.practice_questions;
create policy "Public read" on public.practice_questions for select to anon, authenticated using (true);

drop policy if exists "Signed-in read" on public.writing_questions;
drop policy if exists "Public read" on public.writing_questions;
create policy "Public read" on public.writing_questions for select to anon, authenticated using (true);

drop policy if exists "Signed-in submit attempts" on public.quiz_attempts;
drop policy if exists "Students can submit attempts" on public.quiz_attempts;
create policy "Students can submit attempts" on public.quiz_attempts
  for insert to anon, authenticated with check (true);

grant execute on function public.battle_create_room(text, text) to anon, authenticated;
grant execute on function public.battle_join(text, text, text) to anon, authenticated;
grant execute on function public.battle_ping(text) to anon, authenticated;
grant execute on function public.battle_set_fanwen(text, text[]) to anon, authenticated;
grant execute on function public.battle_begin(text, jsonb) to anon, authenticated;
grant execute on function public.battle_submit(text, integer) to anon, authenticated;
grant execute on function public.battle_open_key(text) to anon, authenticated;
grant execute on function public.battle_reveal(text, jsonb) to anon, authenticated;
grant execute on function public.battle_next(text) to anon, authenticated;
grant execute on function public.battle_close(text) to anon, authenticated;
grant execute on function public.battle_state(text, text) to anon, authenticated;
