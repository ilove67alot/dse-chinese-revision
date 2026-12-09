-- Live battle (即時對戰). Safe to run more than once.
--
-- The website uses the anon key. It may create a room, join by code, submit
-- one answer, and read public state. It cannot update another player's score
-- or read correct_index before the question is closed.
--
-- Those actions go through the battle_* functions below (security definer).
-- Direct table access is revoked and blocked by row level security. The
-- functions hide host_token, player_token, and the answer key. Grading uses
-- the same numbers as api/_lib/battle.php: 600 plus up to 400 for speed,
-- within 20 seconds. PHP checks the answer; this file rejects a score that
-- does not match that check.

do $$
begin
  if not exists (select 1 from pg_roles where rolname = 'anon') then
    create role anon nologin;
  end if;
  if not exists (select 1 from pg_roles where rolname = 'authenticated') then
    create role authenticated nologin;
  end if;
end $$;

create table if not exists public.rooms (
  id             uuid primary key default gen_random_uuid(),
  code           text not null unique,
  host_token     text not null unique,
  status         text not null default 'lobby'
                   check (status in ('lobby', 'question', 'reveal', 'finished', 'ended')),
  fanwen_codes   text[] not null default '{}',
  current_index  int,
  question_count int not null default 0 check (question_count between 0 and 12),
  created_at     timestamptz not null default clock_timestamp(),
  host_seen_at   timestamptz not null default clock_timestamp(),
  check (code ~ '^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{4,6}$'),
  check (host_token ~ '^[0-9a-f]{64}$')
);

create table if not exists public.players (
  id           uuid primary key default gen_random_uuid(),
  room_id      uuid not null references public.rooms (id) on delete cascade,
  nickname     text not null,
  player_token text not null unique,
  score        int  not null default 0 check (score between 0 and 20000),
  joined_at    timestamptz not null default clock_timestamp(),
  check (char_length(nickname) between 1 and 16),
  check (player_token ~ '^[0-9a-f]{64}$'),
  unique (room_id, nickname)
);

create table if not exists public.questions (
  id            uuid primary key default gen_random_uuid(),
  room_id       uuid not null references public.rooms (id) on delete cascade,
  sort_order    int  not null check (sort_order between 1 and 12),
  qtype         text not null check (qtype in ('def_to_word', 'sentence_to_word', 'word_to_meaning')),
  prompt        text not null check (char_length(prompt) between 1 and 800),
  options       jsonb not null,
  correct_index int  not null check (correct_index between 0 and 3),
  opened_at     timestamptz,
  closed_at     timestamptz,
  unique (room_id, sort_order),
  check (jsonb_typeof(options) = 'array' and jsonb_array_length(options) = 4)
);

create table if not exists public.answers (
  id           uuid primary key default gen_random_uuid(),
  question_id  uuid not null references public.questions (id) on delete cascade,
  player_id    uuid not null references public.players (id) on delete cascade,
  choice_index int  not null check (choice_index between 0 and 3),
  submitted_at timestamptz not null default clock_timestamp(),
  points       int  not null default 0 check (points between 0 and 1000),
  unique (question_id, player_id)
);

create index if not exists players_room_id_idx on public.players (room_id);
create index if not exists questions_room_id_idx on public.questions (room_id);
create index if not exists answers_question_id_idx on public.answers (question_id);

comment on column public.rooms.host_token is 'Secret held by the host page. Never returned by battle_state.';
comment on column public.players.player_token is 'Secret held by that student. Never returned by battle_state.';
comment on column public.questions.correct_index is 'Answer key. battle_state returns it only after closed_at is set.';

alter table public.rooms enable row level security;
alter table public.players enable row level security;
alter table public.questions enable row level security;
alter table public.answers enable row level security;

revoke all on public.rooms, public.players, public.questions, public.answers
  from public, anon, authenticated;

drop policy if exists "No direct table access" on public.rooms;
create policy "No direct table access" on public.rooms
  for all to anon, authenticated using (false) with check (false);
drop policy if exists "No direct table access" on public.players;
create policy "No direct table access" on public.players
  for all to anon, authenticated using (false) with check (false);
drop policy if exists "No direct table access" on public.questions;
create policy "No direct table access" on public.questions
  for all to anon, authenticated using (false) with check (false);
drop policy if exists "No direct table access" on public.answers;
create policy "No direct table access" on public.answers
  for all to anon, authenticated using (false) with check (false);

-- Internal scoring. Not granted to the API roles.
drop function if exists public.battle_reveal(text, jsonb);
drop function if exists public.battle_points(boolean, integer);

create function public.battle_points(p_correct boolean, p_elapsed_ms integer)
returns integer
language sql
immutable
set search_path = public
as $$
  select case
    when p_correct and p_elapsed_ms >= 0 and p_elapsed_ms < 20000
      then 600 + ((400 * (20000 - p_elapsed_ms)) / 20000)
    else 0
  end;
$$;

revoke all on function public.battle_points(boolean, integer) from public, anon, authenticated;

drop function if exists public.battle_create_room(text, text);
create function public.battle_create_room(p_code text, p_host_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_id uuid;
begin
  if p_code !~ '^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{4,6}$'
     or p_host_token !~ '^[0-9a-f]{64}$' then
    return jsonb_build_object('ok', false, 'error', 'bad_code');
  end if;
  insert into public.rooms (code, host_token)
  values (p_code, p_host_token)
  returning id into v_id;
  return jsonb_build_object('ok', true, 'id', v_id, 'code', p_code);
exception when unique_violation then
  return jsonb_build_object('ok', false, 'error', 'conflict');
end;
$$;

drop function if exists public.battle_join(text, text, text);
create function public.battle_join(p_code text, p_nickname text, p_player_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_id uuid;
begin
  p_code := upper(btrim(p_code));
  p_nickname := btrim(p_nickname);
  if p_player_token !~ '^[0-9a-f]{64}$' then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if p_nickname is null or char_length(p_nickname) < 1 or char_length(p_nickname) > 16
     or p_nickname ~ '[[:cntrl:]]' then
    return jsonb_build_object('ok', false, 'error', 'bad_nickname');
  end if;
  select * into v_room from public.rooms where code = p_code;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'not_found');
  end if;
  if v_room.status in ('ended', 'finished') then
    return jsonb_build_object('ok', false, 'error', 'ended');
  end if;
  if v_room.status <> 'lobby' then
    return jsonb_build_object('ok', false, 'error', 'not_lobby');
  end if;
  insert into public.players (room_id, nickname, player_token)
  values (v_room.id, p_nickname, p_player_token)
  returning id into v_id;
  return jsonb_build_object('ok', true, 'id', v_id, 'room_id', v_room.id, 'code', v_room.code, 'nickname', p_nickname);
exception when unique_violation then
  return jsonb_build_object('ok', false, 'error', 'nickname_taken');
end;
$$;

drop function if exists public.battle_ping(text);
create function public.battle_ping(p_host_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
begin
  select * into v_room from public.rooms where host_token = p_host_token;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if v_room.status <> 'ended' then
    update public.rooms
      set host_seen_at = clock_timestamp()
      where id = v_room.id;
  end if;
  return jsonb_build_object('ok', true, 'code', v_room.code, 'status', v_room.status);
end;
$$;

drop function if exists public.battle_set_fanwen(text, text[]);
create function public.battle_set_fanwen(p_host_token text, p_codes text[])
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_code text;
  v_clean text[] := '{}';
begin
  select * into v_room from public.rooms where host_token = p_host_token for update;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if v_room.status = 'ended' then
    return jsonb_build_object('ok', false, 'error', 'ended');
  end if;
  if v_room.status <> 'lobby' then
    return jsonb_build_object('ok', false, 'error', 'not_lobby');
  end if;
  if p_codes is null or cardinality(p_codes) < 1 or cardinality(p_codes) > 12 then
    return jsonb_build_object('ok', false, 'error', 'no_fanwen');
  end if;
  foreach v_code in array p_codes loop
    if v_code !~ '^[a-z0-9]{2,32}$' or v_code = any (v_clean) then
      return jsonb_build_object('ok', false, 'error', 'no_fanwen');
    end if;
    v_clean := array_append(v_clean, v_code);
  end loop;
  update public.rooms
    set fanwen_codes = v_clean, host_seen_at = clock_timestamp()
    where id = v_room.id;
  return jsonb_build_object('ok', true, 'code', v_room.code, 'fanwen_codes', to_jsonb(v_clean));
end;
$$;

drop function if exists public.battle_begin(text, jsonb);
create function public.battle_begin(p_host_token text, p_questions jsonb)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_n int;
  v_i int;
  v_j int;
  v_item jsonb;
  v_order int;
  v_qtype text;
  v_prompt text;
  v_options jsonb;
  v_correct int;
  v_opt text;
begin
  select * into v_room from public.rooms where host_token = p_host_token for update;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if v_room.status = 'ended' then
    return jsonb_build_object('ok', false, 'error', 'ended');
  end if;
  if v_room.status <> 'lobby' then
    return jsonb_build_object('ok', false, 'error', 'not_lobby');
  end if;
  if coalesce(cardinality(v_room.fanwen_codes), 0) < 1 then
    return jsonb_build_object('ok', false, 'error', 'no_fanwen');
  end if;
  if p_questions is null or jsonb_typeof(p_questions) <> 'array' then
    return jsonb_build_object('ok', false, 'error', 'bad_questions');
  end if;
  v_n := jsonb_array_length(p_questions);
  if v_n < 1 or v_n > 12 then
    return jsonb_build_object('ok', false, 'error', 'bad_questions');
  end if;

  -- Validate every question before inserting, so a rejection does not leave rows behind.
  for v_i in 0 .. v_n - 1 loop
    v_item := p_questions -> v_i;
    if (v_item ->> 'sort_order') !~ '^[0-9]+$'
       or (v_item ->> 'correct_index') !~ '^[0-3]$' then
      return jsonb_build_object('ok', false, 'error', 'bad_questions');
    end if;
    v_order := (v_item ->> 'sort_order')::int;
    v_qtype := v_item ->> 'qtype';
    v_prompt := v_item ->> 'prompt';
    v_options := v_item -> 'options';
    v_correct := (v_item ->> 'correct_index')::int;
    if v_order <> v_i + 1
       or v_qtype not in ('def_to_word', 'sentence_to_word', 'word_to_meaning')
       or v_prompt is null or char_length(v_prompt) < 1 or char_length(v_prompt) > 800
       or v_options is null or jsonb_typeof(v_options) <> 'array' or jsonb_array_length(v_options) <> 4
       or v_correct < 0 or v_correct > 3 then
      return jsonb_build_object('ok', false, 'error', 'bad_questions');
    end if;
    for v_j in 0 .. 3 loop
      v_opt := v_options ->> v_j;
      if v_opt is null or char_length(v_opt) < 1 or char_length(v_opt) > 200 then
        return jsonb_build_object('ok', false, 'error', 'bad_questions');
      end if;
    end loop;
  end loop;

  for v_i in 0 .. v_n - 1 loop
    v_item := p_questions -> v_i;
    if (v_item ->> 'sort_order') !~ '^[0-9]+$'
       or (v_item ->> 'correct_index') !~ '^[0-3]$' then
      return jsonb_build_object('ok', false, 'error', 'bad_questions');
    end if;
    v_order := (v_item ->> 'sort_order')::int;
    v_qtype := v_item ->> 'qtype';
    v_prompt := v_item ->> 'prompt';
    v_options := v_item -> 'options';
    v_correct := (v_item ->> 'correct_index')::int;
    if v_order <> v_i + 1
       or v_qtype not in ('def_to_word', 'sentence_to_word', 'word_to_meaning')
       or v_prompt is null or char_length(v_prompt) < 1 or char_length(v_prompt) > 800
       or v_options is null or jsonb_typeof(v_options) <> 'array' or jsonb_array_length(v_options) <> 4
       or v_correct < 0 or v_correct > 3 then
      return jsonb_build_object('ok', false, 'error', 'bad_questions');
    end if;
    for v_j in 0 .. 3 loop
      v_opt := v_options ->> v_j;
      if v_opt is null or char_length(v_opt) < 1 or char_length(v_opt) > 200 then
        return jsonb_build_object('ok', false, 'error', 'bad_questions');
      end if;
    end loop;
    insert into public.questions (room_id, sort_order, qtype, prompt, options, correct_index, opened_at)
    values (
      v_room.id, v_order, v_qtype, v_prompt, v_options, v_correct,
      case when v_order = 1 then clock_timestamp() else null end
    );
  end loop;

  update public.rooms
    set status = 'question',
        current_index = 1,
        question_count = v_n,
        host_seen_at = clock_timestamp()
    where id = v_room.id;

  return jsonb_build_object('ok', true, 'code', v_room.code, 'question_count', v_n);
end;
$$;

drop function if exists public.battle_submit(text, integer);
create function public.battle_submit(p_player_token text, p_choice integer)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_player public.players%rowtype;
  v_room public.rooms%rowtype;
  v_question public.questions%rowtype;
  v_id uuid;
begin
  if p_player_token !~ '^[0-9a-f]{64}$' or p_choice is null or p_choice < 0 or p_choice > 3 then
    return jsonb_build_object('ok', false, 'error', 'bad_choice');
  end if;
  select * into v_player from public.players where player_token = p_player_token;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  select * into v_room from public.rooms where id = v_player.room_id for update;
  if v_room.status = 'ended' then
    return jsonb_build_object('ok', false, 'error', 'ended');
  end if;
  if v_room.status <> 'question' then
    return jsonb_build_object('ok', false, 'error', 'not_question');
  end if;
  select * into v_question
    from public.questions
    where room_id = v_room.id and sort_order = v_room.current_index
    for update;
  if not found or v_question.opened_at is null then
    return jsonb_build_object('ok', false, 'error', 'not_question');
  end if;
  if v_question.closed_at is not null then
    return jsonb_build_object('ok', false, 'error', 'closed');
  end if;
  if v_question.opened_at + interval '20 seconds' <= clock_timestamp() then
    return jsonb_build_object('ok', false, 'error', 'time');
  end if;
  insert into public.answers (question_id, player_id, choice_index, submitted_at)
  values (v_question.id, v_player.id, p_choice, clock_timestamp())
  on conflict (question_id, player_id) do nothing
  returning id into v_id;
  if v_id is null then
    return jsonb_build_object('ok', false, 'error', 'duplicate');
  end if;
  return jsonb_build_object('ok', true, 'accepted', true);
end;
$$;

-- Host only. Returns the open question's answer key so PHP can grade.
-- battle_state never returns this while the question is open.
drop function if exists public.battle_open_key(text);
create function public.battle_open_key(p_host_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_question public.questions%rowtype;
  v_answers jsonb;
begin
  select * into v_room from public.rooms where host_token = p_host_token;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if v_room.status <> 'question' then
    return jsonb_build_object('ok', false, 'error', 'not_question');
  end if;
  select * into v_question
    from public.questions
    where room_id = v_room.id and sort_order = v_room.current_index and closed_at is null;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'not_question');
  end if;
  select coalesce(jsonb_agg(jsonb_build_object(
    'player_id', a.player_id,
    'choice_index', a.choice_index,
    'submitted_at', a.submitted_at
  )), '[]'::jsonb)
  into v_answers
  from public.answers a
  where a.question_id = v_question.id;

  return jsonb_build_object(
    'ok', true,
    'code', v_room.code,
    'opened_at', v_question.opened_at,
    'correct_index', v_question.correct_index,
    'answers', v_answers
  );
end;
$$;

drop function if exists public.battle_reveal(text, jsonb);
create function public.battle_reveal(p_host_token text, p_awards jsonb)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_question public.questions%rowtype;
  v_answer public.answers%rowtype;
  v_count int;
  v_k int;
  v_found boolean;
  v_points int;
  v_elapsed int;
  v_expected int;
  v_apply jsonb := '[]'::jsonb;
begin
  select * into v_room from public.rooms where host_token = p_host_token for update;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if v_room.status = 'reveal' then
    return jsonb_build_object('ok', true, 'code', v_room.code, 'status', 'reveal');
  end if;
  if v_room.status = 'ended' then
    return jsonb_build_object('ok', false, 'error', 'ended');
  end if;
  if v_room.status <> 'question' then
    return jsonb_build_object('ok', false, 'error', 'not_question');
  end if;
  select * into v_question
    from public.questions
    where room_id = v_room.id and sort_order = v_room.current_index
    for update;
  if not found or v_question.closed_at is not null then
    return jsonb_build_object('ok', false, 'error', 'not_question');
  end if;

  select count(*) into v_count from public.answers where question_id = v_question.id;
  if p_awards is null or jsonb_typeof(p_awards) <> 'array' or jsonb_array_length(p_awards) <> v_count then
    return jsonb_build_object('ok', false, 'error', 'score_mismatch');
  end if;

  for v_answer in
    select * from public.answers where question_id = v_question.id
  loop
    v_found := false;
    v_points := null;
    for v_k in 0 .. jsonb_array_length(p_awards) - 1 loop
      if (p_awards -> v_k ->> 'player_id') = v_answer.player_id::text then
        if (p_awards -> v_k ->> 'points') !~ '^[0-9]+$' then
          return jsonb_build_object('ok', false, 'error', 'score_mismatch');
        end if;
        v_points := (p_awards -> v_k ->> 'points')::int;
        v_found := true;
        exit;
      end if;
    end loop;
    if not v_found or v_points is null then
      return jsonb_build_object('ok', false, 'error', 'score_mismatch');
    end if;
    v_elapsed := floor(extract(epoch from (v_answer.submitted_at - v_question.opened_at)) * 1000)::int;
    v_expected := public.battle_points(v_answer.choice_index = v_question.correct_index, v_elapsed);
    if (v_expected = 0) <> (v_points = 0) or abs(v_expected - v_points) > 1 then
      return jsonb_build_object('ok', false, 'error', 'score_mismatch');
    end if;
    v_apply := v_apply || jsonb_build_object('answer_id', v_answer.id, 'player_id', v_answer.player_id, 'points', v_expected);
  end loop;

  for v_k in 0 .. jsonb_array_length(v_apply) - 1 loop
    update public.answers
      set points = (v_apply -> v_k ->> 'points')::int
      where id = (v_apply -> v_k ->> 'answer_id')::uuid;
    update public.players
      set score = score + (v_apply -> v_k ->> 'points')::int
      where id = (v_apply -> v_k ->> 'player_id')::uuid;
  end loop;

  update public.questions set closed_at = clock_timestamp() where id = v_question.id;
  update public.rooms
    set status = 'reveal', host_seen_at = clock_timestamp()
    where id = v_room.id;

  return jsonb_build_object('ok', true, 'code', v_room.code, 'status', 'reveal');
end;
$$;

drop function if exists public.battle_next(text);
create function public.battle_next(p_host_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_opened int;
begin
  select * into v_room from public.rooms where host_token = p_host_token for update;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  if v_room.status = 'ended' then
    return jsonb_build_object('ok', false, 'error', 'ended');
  end if;
  if v_room.status <> 'reveal' then
    return jsonb_build_object('ok', false, 'error', 'not_reveal');
  end if;
  if v_room.current_index < v_room.question_count then
    update public.questions
      set opened_at = clock_timestamp()
      where room_id = v_room.id
        and sort_order = v_room.current_index + 1
        and opened_at is null;
    get diagnostics v_opened = row_count;
    if v_opened <> 1 then
      return jsonb_build_object('ok', false, 'error', 'not_reveal');
    end if;
    update public.rooms
      set current_index = current_index + 1,
          status = 'question',
          host_seen_at = clock_timestamp()
      where id = v_room.id;
    return jsonb_build_object('ok', true, 'code', v_room.code, 'status', 'question');
  end if;
  update public.rooms
    set status = 'finished', host_seen_at = clock_timestamp()
    where id = v_room.id;
  return jsonb_build_object('ok', true, 'code', v_room.code, 'status', 'finished');
end;
$$;

drop function if exists public.battle_close(text);
create function public.battle_close(p_host_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
begin
  select * into v_room from public.rooms where host_token = p_host_token for update;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'forbidden');
  end if;
  update public.rooms
    set status = 'ended', host_seen_at = clock_timestamp()
    where id = v_room.id;
  return jsonb_build_object('ok', true, 'code', v_room.code, 'status', 'ended');
end;
$$;

-- Public poll. Correct index is null until the question is closed.
-- Other students' choices are hidden until then. Tokens are never included.
drop function if exists public.battle_state(text, text);
create function public.battle_state(p_code text, p_player_token text)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_room public.rooms%rowtype;
  v_player public.players%rowtype;
  v_players jsonb;
  v_questions jsonb;
  v_answers jsonb;
  v_you jsonb := 'null'::jsonb;
  v_choice int;
begin
  p_code := upper(btrim(coalesce(p_code, '')));
  select * into v_room from public.rooms where code = p_code;
  if not found then
    return jsonb_build_object('ok', false, 'error', 'not_found');
  end if;

  if v_room.status <> 'ended' and (
       v_room.host_seen_at < clock_timestamp() - interval '45 seconds'
       or v_room.created_at < clock_timestamp() - interval '6 hours'
     ) then
    update public.rooms set status = 'ended' where id = v_room.id and status <> 'ended';
    v_room.status := 'ended';
  end if;

  select coalesce(jsonb_agg(jsonb_build_object(
    'id', p.id,
    'nickname', p.nickname,
    'score', p.score,
    'joined_at', p.joined_at
  ) order by p.joined_at), '[]'::jsonb)
  into v_players
  from public.players p
  where p.room_id = v_room.id;

  select coalesce(jsonb_agg(jsonb_build_object(
    'id', q.id,
    'sort_order', q.sort_order,
    'qtype', q.qtype,
    'prompt', q.prompt,
    'options', q.options,
    'correct_index', case when q.closed_at is not null then q.correct_index else null end,
    'opened_at', q.opened_at,
    'closed_at', q.closed_at
  ) order by q.sort_order), '[]'::jsonb)
  into v_questions
  from public.questions q
  where q.room_id = v_room.id
    and q.sort_order = v_room.current_index
    and q.opened_at is not null;

  select coalesce(jsonb_agg(
    case when q.closed_at is null then
      jsonb_build_object('question_id', a.question_id, 'player_id', a.player_id)
    else
      jsonb_build_object(
        'question_id', a.question_id,
        'player_id', a.player_id,
        'choice_index', a.choice_index,
        'points', a.points
      )
    end
  ), '[]'::jsonb)
  into v_answers
  from public.answers a
  join public.questions q on q.id = a.question_id
  where q.room_id = v_room.id
    and q.sort_order = v_room.current_index
    and q.opened_at is not null;

  if coalesce(p_player_token, '') ~ '^[0-9a-f]{64}$' then
    select * into v_player
      from public.players
      where room_id = v_room.id and player_token = p_player_token;
    if found then
      select a.choice_index into v_choice
        from public.answers a
        join public.questions q on q.id = a.question_id
        where a.player_id = v_player.id
          and q.room_id = v_room.id
          and q.sort_order = v_room.current_index;
      v_you := jsonb_build_object(
        'id', v_player.id,
        'nickname', v_player.nickname,
        'choice_index', v_choice
      );
    end if;
  end if;

  return jsonb_build_object(
    'ok', true,
    'server_now', clock_timestamp(),
    'room', jsonb_build_object(
      'id', v_room.id,
      'code', v_room.code,
      'status', v_room.status,
      'fanwen_codes', to_jsonb(v_room.fanwen_codes),
      'current_index', v_room.current_index,
      'question_count', v_room.question_count,
      'host_seen_at', v_room.host_seen_at
    ),
    'players', v_players,
    'questions', v_questions,
    'answers', v_answers,
    'you', v_you
  );
end;
$$;

revoke all on function public.battle_create_room(text, text) from public;
revoke all on function public.battle_join(text, text, text) from public;
revoke all on function public.battle_ping(text) from public;
revoke all on function public.battle_set_fanwen(text, text[]) from public;
revoke all on function public.battle_begin(text, jsonb) from public;
revoke all on function public.battle_submit(text, integer) from public;
revoke all on function public.battle_open_key(text) from public;
revoke all on function public.battle_reveal(text, jsonb) from public;
revoke all on function public.battle_next(text) from public;
revoke all on function public.battle_close(text) from public;
revoke all on function public.battle_state(text, text) from public;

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
