CREATE TABLE IF NOT EXISTS users (
  id BIGSERIAL PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role VARCHAR(20) NOT NULL CHECK (role IN ('admin', 'author', 'player')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS posts (
  id BIGSERIAL PRIMARY KEY,
  author_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
  content_type VARCHAR(20) NOT NULL DEFAULT 'post' CHECK (content_type IN ('post', 'page')),
  slug VARCHAR(190) NOT NULL UNIQUE,
  title VARCHAR(255) NOT NULL,
  category VARCHAR(120) NOT NULL DEFAULT '',
  body TEXT NOT NULL DEFAULT '',
  preview_text TEXT NOT NULL DEFAULT '',
  full_text TEXT NOT NULL DEFAULT '',
  seo_description VARCHAR(320) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL CHECK (status IN ('draft', 'published')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  published_at TIMESTAMPTZ
);

CREATE TABLE IF NOT EXISTS media (
  id BIGSERIAL PRIMARY KEY,
  post_id BIGINT REFERENCES posts(id) ON DELETE CASCADE,
  owner_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(255) NOT NULL,
  stored_path VARCHAR(255) NOT NULL DEFAULT '',
  kind VARCHAR(20) NOT NULL DEFAULT 'file' CHECK (kind IN ('image', 'video', 'file')),
  mime_type VARCHAR(120) NOT NULL,
  size_bytes BIGINT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_posts_status_published_at ON posts(status, published_at DESC);

ALTER TABLE posts ADD COLUMN IF NOT EXISTS content_type VARCHAR(20) NOT NULL DEFAULT 'post';
ALTER TABLE posts ADD COLUMN IF NOT EXISTS body TEXT NOT NULL DEFAULT '';
ALTER TABLE posts ADD COLUMN IF NOT EXISTS preview_text TEXT NOT NULL DEFAULT '';
ALTER TABLE posts ADD COLUMN IF NOT EXISTS full_text TEXT NOT NULL DEFAULT '';
ALTER TABLE posts ADD COLUMN IF NOT EXISTS category VARCHAR(120) NOT NULL DEFAULT '';
ALTER TABLE posts ALTER COLUMN author_id DROP NOT NULL;
ALTER TABLE posts ALTER COLUMN body SET DEFAULT '';

DO $$
BEGIN
  IF EXISTS (
    SELECT 1
    FROM information_schema.columns
    WHERE table_name = 'posts' AND column_name = 'body'
  ) THEN
    EXECUTE 'UPDATE posts SET full_text = body WHERE full_text = '''' AND COALESCE(body, '''') <> ''''';
  END IF;
END $$;

UPDATE posts SET body = full_text WHERE body = '' AND COALESCE(full_text, '') <> '';
UPDATE posts SET preview_text = seo_description WHERE preview_text = '' AND COALESCE(seo_description, '') <> '';

CREATE INDEX IF NOT EXISTS idx_posts_type_status_published_at ON posts(content_type, status, published_at DESC);

ALTER TABLE media ADD COLUMN IF NOT EXISTS post_id BIGINT;
ALTER TABLE media ADD COLUMN IF NOT EXISTS stored_path VARCHAR(255) NOT NULL DEFAULT '';
ALTER TABLE media ADD COLUMN IF NOT EXISTS kind VARCHAR(20) NOT NULL DEFAULT 'file';

INSERT INTO posts (author_id, content_type, slug, title, body, preview_text, full_text, seo_description, status, created_at, published_at)
SELECT NULL, 'page', 'o-proekte.html', 'О проекте', 'Это статичная страница о проекте.', '', 'Это статичная страница о проекте.', '', 'published', NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM posts WHERE slug = 'o-proekte.html');

INSERT INTO posts (author_id, content_type, slug, title, body, preview_text, full_text, seo_description, status, created_at, published_at)
SELECT NULL, 'page', 'uslugi.html', 'Услуги', 'Здесь будет описание услуг.', '', 'Здесь будет описание услуг.', '', 'published', NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM posts WHERE slug = 'uslugi.html');

INSERT INTO posts (author_id, content_type, slug, title, body, preview_text, full_text, seo_description, status, created_at, published_at)
SELECT NULL, 'page', 'kontakty.html', 'Контакты', 'Контактная информация.', '', 'Контактная информация.', '', 'published', NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM posts WHERE slug = 'kontakty.html');

INSERT INTO posts (author_id, content_type, slug, title, body, preview_text, full_text, seo_description, status, created_at, published_at)
SELECT NULL, 'page', 'rekvizity.html', 'Реквизиты', 'Реквизиты компании.', '', 'Реквизиты компании.', '', 'published', NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM posts WHERE slug = 'rekvizity.html');

CREATE TABLE IF NOT EXISTS categories (
  id BIGSERIAL PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(64) NOT NULL UNIQUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO categories (name, slug)
SELECT 'Новости', 'news'
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug = 'news');

ALTER TABLE posts ADD COLUMN IF NOT EXISTS category_id BIGINT REFERENCES categories(id) ON DELETE SET NULL;

UPDATE posts
SET category_id = (SELECT id FROM categories WHERE slug = 'news' LIMIT 1)
WHERE content_type = 'post' AND category_id IS NULL;

ALTER TABLE posts DROP COLUMN IF EXISTS category;

ALTER TABLE posts DROP CONSTRAINT IF EXISTS posts_must_have_category_for_post;
ALTER TABLE posts ADD CONSTRAINT posts_must_have_category_for_post
  CHECK (content_type <> 'post' OR category_id IS NOT NULL);

-- Никнеймы пользователей (уникальность без учёта регистра)
ALTER TABLE users ADD COLUMN IF NOT EXISTS nickname VARCHAR(64);
UPDATE users SET nickname = 'user_' || id::text WHERE nickname IS NULL OR trim(nickname) = '';
ALTER TABLE users ALTER COLUMN nickname SET NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_nickname_lower ON users (LOWER(nickname));

ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check;
ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('admin', 'author', 'player'));

-- Core game tables
CREATE TABLE IF NOT EXISTS games (
  id UUID PRIMARY KEY,
  created_by BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
  board_template_id BIGINT,
  status VARCHAR(20) NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting', 'active', 'finished', 'cancelled')),
  max_players SMALLINT NOT NULL DEFAULT 8 CHECK (max_players BETWEEN 1 AND 8),
  allow_bots BOOLEAN NOT NULL DEFAULT TRUE,
  winner_player_id BIGINT,
  started_at TIMESTAMPTZ,
  finished_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE games DROP CONSTRAINT IF EXISTS games_max_players_check;
ALTER TABLE games ADD CONSTRAINT games_max_players_check CHECK (max_players BETWEEN 1 AND 8);
ALTER TABLE games DROP COLUMN IF EXISTS title;

CREATE TABLE IF NOT EXISTS game_players (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
  seat_no SMALLINT NOT NULL,
  nickname_snapshot VARCHAR(64) NOT NULL,
  is_bot BOOLEAN NOT NULL DEFAULT FALSE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  cash INT NOT NULL DEFAULT 1500,
  position SMALLINT NOT NULL DEFAULT 0 CHECK (position BETWEEN 0 AND 120),
  in_jail BOOLEAN NOT NULL DEFAULT FALSE,
  jail_turns SMALLINT NOT NULL DEFAULT 0,
  bankrupt BOOLEAN NOT NULL DEFAULT FALSE,
  joined_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  left_at TIMESTAMPTZ,
  UNIQUE (game_id, seat_no),
  UNIQUE (game_id, user_id)
);

CREATE TABLE IF NOT EXISTS game_state_snapshots (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  version_no BIGINT NOT NULL,
  state_json JSONB NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (game_id, version_no)
);

CREATE TABLE IF NOT EXISTS game_events (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  event_seq BIGINT NOT NULL,
  event_type VARCHAR(64) NOT NULL,
  actor_user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
  actor_player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  client_msg_id VARCHAR(64),
  payload_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (game_id, event_seq),
  UNIQUE (game_id, client_msg_id)
);

CREATE TABLE IF NOT EXISTS game_transactions (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  from_player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  to_player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  amount INT NOT NULL,
  reason VARCHAR(80) NOT NULL,
  event_id BIGINT REFERENCES game_events(id) ON DELETE SET NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS game_chat_messages (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  from_player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  to_player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  is_private BOOLEAN NOT NULL DEFAULT FALSE,
  message TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS game_invites (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  token VARCHAR(72) NOT NULL UNIQUE,
  created_by_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  invited_user_id BIGINT REFERENCES users(id) ON DELETE CASCADE,
  status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'accepted', 'revoked', 'expired')),
  expires_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  accepted_at TIMESTAMPTZ
);

CREATE TABLE IF NOT EXISTS game_board_templates (
  id BIGSERIAL PRIMARY KEY,
  created_by BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
  name VARCHAR(120) NOT NULL UNIQUE,
  is_default BOOLEAN NOT NULL DEFAULT FALSE,
  is_published BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS game_board_cells (
  id BIGSERIAL PRIMARY KEY,
  board_template_id BIGINT NOT NULL REFERENCES game_board_templates(id) ON DELETE CASCADE,
  position SMALLINT NOT NULL CHECK (position BETWEEN 0 AND 120),
  cell_type VARCHAR(24) NOT NULL,
  title VARCHAR(120) NOT NULL,
  buy_price INT NOT NULL DEFAULT 0,
  rent_rules JSONB NOT NULL DEFAULT '{}'::jsonb,
  extra_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  UNIQUE (board_template_id, position)
);

ALTER TABLE game_board_cells DROP CONSTRAINT IF EXISTS game_board_cells_position_check;
ALTER TABLE game_board_cells ADD CONSTRAINT game_board_cells_position_check CHECK (position BETWEEN 0 AND 120);
ALTER TABLE game_players DROP CONSTRAINT IF EXISTS game_players_position_check;
ALTER TABLE game_players ADD CONSTRAINT game_players_position_check CHECK (position BETWEEN 0 AND 120);

CREATE TABLE IF NOT EXISTS game_property_state (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  cell_position SMALLINT NOT NULL CHECK (cell_position BETWEEN 0 AND 120),
  owner_player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  houses SMALLINT NOT NULL DEFAULT 0 CHECK (houses BETWEEN 0 AND 4),
  has_hotel BOOLEAN NOT NULL DEFAULT FALSE,
  mortgaged BOOLEAN NOT NULL DEFAULT FALSE,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (game_id, cell_position)
);

ALTER TABLE game_property_state DROP CONSTRAINT IF EXISTS game_property_state_cell_position_check;
ALTER TABLE game_property_state ADD CONSTRAINT game_property_state_cell_position_check CHECK (cell_position BETWEEN 0 AND 120);

CREATE TABLE IF NOT EXISTS game_turns (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  turn_no BIGINT NOT NULL,
  player_id BIGINT REFERENCES game_players(id) ON DELETE SET NULL,
  dice_1 SMALLINT,
  dice_2 SMALLINT,
  started_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  ended_at TIMESTAMPTZ,
  UNIQUE (game_id, turn_no)
);

CREATE TABLE IF NOT EXISTS game_trades (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  proposer_player_id BIGINT NOT NULL REFERENCES game_players(id) ON DELETE CASCADE,
  target_player_id BIGINT NOT NULL REFERENCES game_players(id) ON DELETE CASCADE,
  status VARCHAR(20) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'accepted', 'rejected', 'cancelled')),
  note TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS game_trade_items (
  id BIGSERIAL PRIMARY KEY,
  trade_id BIGINT NOT NULL REFERENCES game_trades(id) ON DELETE CASCADE,
  offered_by_player_id BIGINT NOT NULL REFERENCES game_players(id) ON DELETE CASCADE,
  item_type VARCHAR(20) NOT NULL CHECK (item_type IN ('cash', 'property')),
  cash_amount INT,
  property_position SMALLINT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS game_player_stats (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL REFERENCES games(id) ON DELETE CASCADE,
  player_id BIGINT NOT NULL REFERENCES game_players(id) ON DELETE CASCADE,
  turns_count INT NOT NULL DEFAULT 0,
  rent_paid INT NOT NULL DEFAULT 0,
  rent_received INT NOT NULL DEFAULT 0,
  taxes_paid INT NOT NULL DEFAULT 0,
  cards_drawn INT NOT NULL DEFAULT 0,
  jail_visits INT NOT NULL DEFAULT 0,
  distance_moved INT NOT NULL DEFAULT 0,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (game_id, player_id)
);

CREATE TABLE IF NOT EXISTS game_history_archive (
  id BIGSERIAL PRIMARY KEY,
  game_id UUID NOT NULL UNIQUE REFERENCES games(id) ON DELETE CASCADE,
  summary_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_games_status ON games (status);
CREATE INDEX IF NOT EXISTS idx_games_created_at ON games (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_game_players_game ON game_players (game_id);
CREATE INDEX IF NOT EXISTS idx_game_events_game_seq ON game_events (game_id, event_seq);
CREATE INDEX IF NOT EXISTS idx_game_events_created_at ON game_events (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_game_chat_game_created ON game_chat_messages (game_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_game_invites_user_status ON game_invites (invited_user_id, status);
CREATE INDEX IF NOT EXISTS idx_game_transactions_game_created ON game_transactions (game_id, created_at DESC);

-- ---------------------------------------------------------------------------
-- Этап 1–2: серверный движок и доска-граф
-- Состояние партии целиком в games.state (JSONB), version растёт на каждое изменение.
ALTER TABLE games ADD COLUMN IF NOT EXISTS state JSONB;
ALTER TABLE games ADD COLUMN IF NOT EXISTS version INT NOT NULL DEFAULT 0;
ALTER TABLE games ADD COLUMN IF NOT EXISTS tick_at TIMESTAMPTZ;
ALTER TABLE games ADD COLUMN IF NOT EXISTS settings JSONB NOT NULL DEFAULT '{}'::jsonb;
ALTER TABLE games ADD COLUMN IF NOT EXISTS is_public BOOLEAN NOT NULL DEFAULT TRUE;
CREATE INDEX IF NOT EXISTS idx_games_open ON games (status, is_public, created_at DESC);

-- Позиции больше не ограничены сеткой 11×11.
ALTER TABLE game_board_cells DROP CONSTRAINT IF EXISTS game_board_cells_position_check;
ALTER TABLE game_board_cells ADD CONSTRAINT game_board_cells_position_check CHECK (position BETWEEN 0 AND 999);
ALTER TABLE game_players DROP CONSTRAINT IF EXISTS game_players_position_check;
ALTER TABLE game_players ADD CONSTRAINT game_players_position_check CHECK (position BETWEEN 0 AND 999);
ALTER TABLE game_property_state DROP CONSTRAINT IF EXISTS game_property_state_cell_position_check;
ALTER TABLE game_property_state ADD CONSTRAINT game_property_state_cell_position_check CHECK (cell_position BETWEEN 0 AND 999);

-- Связи клеток: направленный граф маршрута. ord = порядок выходов (0 — путь по умолчанию).
CREATE TABLE IF NOT EXISTS game_board_links (
  board_template_id BIGINT NOT NULL REFERENCES game_board_templates(id) ON DELETE CASCADE,
  from_position SMALLINT NOT NULL,
  to_position SMALLINT NOT NULL,
  ord SMALLINT NOT NULL DEFAULT 0,
  PRIMARY KEY (board_template_id, from_position, to_position)
);

ALTER TABLE game_board_templates ADD COLUMN IF NOT EXISTS description VARCHAR(300) NOT NULL DEFAULT '';

-- ---------------------------------------------------------------------------
-- Профиль и рейтинг: Эло по партиям, где было хотя бы два живых игрока.
ALTER TABLE users ADD COLUMN IF NOT EXISTS rating INT NOT NULL DEFAULT 1000;
CREATE INDEX IF NOT EXISTS idx_users_rating ON users (rating DESC);
CREATE INDEX IF NOT EXISTS idx_game_players_user ON game_players (user_id, game_id);

-- ---------------------------------------------------------------------------
-- Магазин и платежи (пока через эмулятор провайдера).
-- Цепочка: заказ → вебхук провайдера (подпись HMAC) → журнал → начисление. Всё в одной транзакции.
CREATE TABLE IF NOT EXISTS shop_orders (
  id UUID PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
  item_code VARCHAR(40) NOT NULL,
  amount_kop INT NOT NULL CHECK (amount_kop > 0),
  currency CHAR(3) NOT NULL DEFAULT 'RUB',
  status VARCHAR(12) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'paid', 'failed', 'cancelled', 'refunded')),
  provider VARCHAR(20) NOT NULL DEFAULT 'emulator',
  provider_payment_id VARCHAR(80),
  idempotency_key VARCHAR(64) NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  paid_at TIMESTAMPTZ,
  UNIQUE (user_id, idempotency_key)
);
CREATE INDEX IF NOT EXISTS idx_shop_orders_user ON shop_orders (user_id, created_at DESC);

-- Сырые уведомления провайдера. event_id уникален: повтор вебхука ничего не начислит дважды.
CREATE TABLE IF NOT EXISTS payment_events (
  id BIGSERIAL PRIMARY KEY,
  provider VARCHAR(20) NOT NULL,
  event_id VARCHAR(80) NOT NULL,
  order_id UUID,
  event_type VARCHAR(40) NOT NULL,
  payload JSONB NOT NULL,
  result VARCHAR(40) NOT NULL DEFAULT '',
  received_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (provider, event_id)
);

-- Журнал денег и начислений: только добавление.
CREATE TABLE IF NOT EXISTS ledger_entries (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
  order_id UUID REFERENCES shop_orders(id),
  kind VARCHAR(20) NOT NULL CHECK (kind IN ('payment', 'grant', 'refund')),
  item_code VARCHAR(40) NOT NULL,
  amount_kop INT NOT NULL DEFAULT 0,
  note VARCHAR(200) NOT NULL DEFAULT '',
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_ledger_order_kind ON ledger_entries (order_id, kind) WHERE order_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS user_items (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  item_code VARCHAR(40) NOT NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'purchase',
  acquired_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  PRIMARY KEY (user_id, item_code)
);

ALTER TABLE users ADD COLUMN IF NOT EXISTS equipped JSONB NOT NULL DEFAULT '{}'::jsonb;
ALTER TABLE users ADD COLUMN IF NOT EXISTS plus_until TIMESTAMPTZ;

CREATE TABLE IF NOT EXISTS season_progress (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  season VARCHAR(10) NOT NULL,
  xp INT NOT NULL DEFAULT 0,
  has_pass BOOLEAN NOT NULL DEFAULT FALSE,
  PRIMARY KEY (user_id, season)
);

-- Задания сезона: прогресс по периоду (d:YYYY-MM-DD или w:YYYY-Www, по Москве).
CREATE TABLE IF NOT EXISTS quest_progress (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  period_key VARCHAR(16) NOT NULL,
  quest VARCHAR(24) NOT NULL,
  progress INT NOT NULL DEFAULT 0,
  done_at TIMESTAMPTZ,
  PRIMARY KEY (user_id, period_key, quest)
);

-- ---------------------------------------------------------------------------
-- Ограничение частоты запросов (фиксированное окно на ключ).
CREATE UNLOGGED TABLE IF NOT EXISTS rate_limits (
  bucket VARCHAR(120) PRIMARY KEY,
  window_start TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  hits INT NOT NULL DEFAULT 0
);

-- Встроенное поле без чужого товарного знака в названии.
UPDATE game_board_templates SET name = 'Классическое кольцо'
WHERE name = 'Классическая Монополия'
  AND NOT EXISTS (SELECT 1 FROM game_board_templates WHERE name = 'Классическое кольцо');

-- Друзья: заявка requester → addressee; accepted — взаимная дружба.
CREATE TABLE IF NOT EXISTS friendships (
  requester_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  addressee_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  status VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'accepted')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  PRIMARY KEY (requester_id, addressee_id),
  CHECK (requester_id <> addressee_id)
);
CREATE INDEX IF NOT EXISTS idx_friendships_addressee ON friendships (addressee_id, status);
ALTER TABLE users ADD COLUMN IF NOT EXISTS last_seen_at TIMESTAMPTZ;

-- Рейтинговый поиск: очередь (строка живёт, пока игрок ищет или не забрал найденную партию).
CREATE TABLE IF NOT EXISTS match_queue (
  user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  mode VARCHAR(20) NOT NULL DEFAULT 'classic',
  rating INT NOT NULL,
  joined_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  seen_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  game_id UUID
);
CREATE INDEX IF NOT EXISTS idx_match_queue_mode ON match_queue (mode, joined_at);

-- Изменения рейтинга по партиям: таблица лидеров недели и «+N» на экране итогов.
CREATE TABLE IF NOT EXISTS rating_events (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  game_id UUID NOT NULL,
  delta INT NOT NULL,
  rating_after INT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_rating_events_time ON rating_events (created_at);
CREATE INDEX IF NOT EXISTS idx_rating_events_game ON rating_events (game_id);

-- Модерация: жалобы из партии, наказания с причиной и сроком, апелляции.
CREATE TABLE IF NOT EXISTS reports (
  id BIGSERIAL PRIMARY KEY,
  reporter_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  target_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  game_id UUID NOT NULL,
  reason VARCHAR(20) NOT NULL,
  comment VARCHAR(500) NOT NULL DEFAULT '',
  status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved', 'rejected')),
  decision_note VARCHAR(500),
  resolved_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
  resolved_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (reporter_id, target_id, game_id)
);
CREATE INDEX IF NOT EXISTS idx_reports_open ON reports (status, created_at);
CREATE INDEX IF NOT EXISTS idx_reports_target ON reports (target_id, created_at);

CREATE TABLE IF NOT EXISTS sanctions (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  kind VARCHAR(10) NOT NULL CHECK (kind IN ('mute', 'ban')),
  reason VARCHAR(500) NOT NULL,
  report_id BIGINT REFERENCES reports(id) ON DELETE SET NULL,
  game_id UUID,
  created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  expires_at TIMESTAMPTZ,
  revoked_at TIMESTAMPTZ,
  appeal_text VARCHAR(1000),
  appeal_at TIMESTAMPTZ,
  appeal_status VARCHAR(10) NOT NULL DEFAULT 'none' CHECK (appeal_status IN ('none', 'pending', 'accepted', 'rejected')),
  appeal_answer VARCHAR(500)
);
CREATE INDEX IF NOT EXISTS idx_sanctions_user ON sanctions (user_id, kind);
CREATE INDEX IF NOT EXISTS idx_sanctions_appeal ON sanctions (appeal_status);

-- Ежедневная серия входов: награда — опыт сезона, без лутбоксов. День — по Москве.
CREATE TABLE IF NOT EXISTS login_streaks (
  user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  streak INT NOT NULL DEFAULT 0,
  best INT NOT NULL DEFAULT 0,
  last_day DATE NOT NULL
);

-- Поля игроков («Моностейн+»): проверка модератором перед публикацией.
ALTER TABLE game_board_templates ADD COLUMN IF NOT EXISTS review_status VARCHAR(10) NOT NULL DEFAULT 'none';
ALTER TABLE game_board_templates ADD COLUMN IF NOT EXISTS review_note VARCHAR(500);
ALTER TABLE game_board_templates ADD COLUMN IF NOT EXISTS is_player_board BOOLEAN NOT NULL DEFAULT FALSE;

-- Обмен косметикой между друзьями: только вещь на вещь, без денег.
CREATE TABLE IF NOT EXISTS item_trades (
  id BIGSERIAL PRIMARY KEY,
  from_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  to_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  give JSONB NOT NULL,
  get JSONB NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'accepted', 'declined', 'cancelled', 'failed')),
  note VARCHAR(200),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  decided_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS idx_item_trades_to ON item_trades (to_id, status);
CREATE INDEX IF NOT EXISTS idx_item_trades_from ON item_trades (from_id, created_at);

-- Web Push: подписки браузеров и очередь уведомлений («ваш ход», «друг зовёт»).
CREATE TABLE IF NOT EXISTS push_subscriptions (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  endpoint TEXT NOT NULL UNIQUE,
  p256dh VARCHAR(120) NOT NULL,
  auth VARCHAR(40) NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_push_subscriptions_user ON push_subscriptions (user_id);
CREATE TABLE IF NOT EXISTS push_queue (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  kind VARCHAR(10) NOT NULL,
  ref VARCHAR(64) NOT NULL DEFAULT '',
  payload JSONB NOT NULL DEFAULT '{}'::jsonb,
  due_at TIMESTAMPTZ NOT NULL,
  PRIMARY KEY (user_id, kind, ref)
);
CREATE TABLE IF NOT EXISTS push_sent (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  kind VARCHAR(10) NOT NULL,
  ref VARCHAR(64) NOT NULL DEFAULT '',
  sent_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  PRIMARY KEY (user_id, kind, ref)
);

-- Турниры выходного дня: столы по 3–4 игрока, двое лучших проходят дальше, финал — один стол.
CREATE TABLE IF NOT EXISTS tournaments (
  id BIGSERIAL PRIMARY KEY,
  title VARCHAR(80) NOT NULL,
  mode VARCHAR(20) NOT NULL DEFAULT 'classic',
  starts_at TIMESTAMPTZ NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'registration',
  round INT NOT NULL DEFAULT 0,
  max_players INT NOT NULL DEFAULT 32,
  weekly_key VARCHAR(40) UNIQUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  finished_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS idx_tournaments_status ON tournaments (status, starts_at);

CREATE TABLE IF NOT EXISTS tournament_players (
  tournament_id BIGINT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  rating INT NOT NULL DEFAULT 1000,
  registered_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  out_round INT,
  place INT,
  PRIMARY KEY (tournament_id, user_id)
);

CREATE TABLE IF NOT EXISTS tournament_games (
  game_id UUID PRIMARY KEY,
  tournament_id BIGINT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  round INT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_tournament_games_t ON tournament_games (tournament_id, round);

-- Клубы: один клуб на игрока, рейтинг клуба — средний рейтинг пяти сильнейших.
CREATE TABLE IF NOT EXISTS clubs (
  id BIGSERIAL PRIMARY KEY,
  name VARCHAR(32) NOT NULL,
  tag VARCHAR(5) NOT NULL,
  about VARCHAR(300) NOT NULL DEFAULT '',
  is_open BOOLEAN NOT NULL DEFAULT TRUE,
  owner_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_clubs_name ON clubs (LOWER(name));
CREATE UNIQUE INDEX IF NOT EXISTS uq_clubs_tag ON clubs (UPPER(tag));

CREATE TABLE IF NOT EXISTS club_members (
  user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  club_id BIGINT NOT NULL REFERENCES clubs(id) ON DELETE CASCADE,
  role VARCHAR(10) NOT NULL DEFAULT 'member',
  joined_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_club_members_club ON club_members (club_id);

CREATE TABLE IF NOT EXISTS club_requests (
  club_id BIGINT NOT NULL REFERENCES clubs(id) ON DELETE CASCADE,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  PRIMARY KEY (club_id, user_id)
);

-- Быстрые реакции в партии хранятся рядом с чатом: kind = 'react', message — код реакции.
ALTER TABLE game_chat_messages ADD COLUMN IF NOT EXISTS kind VARCHAR(10) NOT NULL DEFAULT 'text';

-- Достижения игроков: одно на код, с партией, в которой получено.
CREATE TABLE IF NOT EXISTS user_achievements (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  code VARCHAR(30) NOT NULL,
  game_id UUID,
  earned_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  PRIMARY KEY (user_id, code)
);

-- Приглашения: личный код игрока и связь «кто кого привёл». Награда обоим — после 3 доигранных партий новичка.
ALTER TABLE users ADD COLUMN IF NOT EXISTS ref_code VARCHAR(12);
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_ref_code ON users (ref_code);
CREATE TABLE IF NOT EXISTS referrals (
  referee_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  referrer_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  rewarded_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS idx_referrals_referrer ON referrals (referrer_id, rewarded_at);

-- Пульс фоновых процессов (bin/tick.php, bin/ws.php) для страницы состояния и /api/v1/health.
CREATE TABLE IF NOT EXISTS app_heartbeats (
  name VARCHAR(20) PRIMARY KEY,
  at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  info JSONB NOT NULL DEFAULT '{}'::jsonb
);

-- Язык интерфейса игрока (для уведомлений вне страницы): ru | en.
ALTER TABLE users ADD COLUMN IF NOT EXISTS lang VARCHAR(2) NOT NULL DEFAULT 'ru';

-- Достижение «Монополист» переименовано в «Магнат» (без отсылок к чужому товарному знаку).
UPDATE user_achievements SET code = 'tycoon' WHERE code = 'monopolist'
  AND NOT EXISTS (SELECT 1 FROM user_achievements u2 WHERE u2.user_id = user_achievements.user_id AND u2.code = 'tycoon');
DELETE FROM user_achievements WHERE code = 'monopolist';

-- Версия встроенного поля: при смене bin/migrate.php перезаписывает его клетки.
ALTER TABLE game_board_templates ADD COLUMN IF NOT EXISTS builtin_version INT NOT NULL DEFAULT 0;
-- Тематические встроенные поля (Stain\Game\BoardThemes): код темы, у остальных NULL.
ALTER TABLE game_board_templates ADD COLUMN IF NOT EXISTS theme VARCHAR(16);
CREATE UNIQUE INDEX IF NOT EXISTS game_board_templates_theme_uq ON game_board_templates (theme) WHERE theme IS NOT NULL;

-- Праздники: сколько партий ярмарки доиграл игрок (для дорожки наград).
CREATE TABLE IF NOT EXISTS holiday_progress (
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  holiday VARCHAR(20) NOT NULL,
  games INT NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, holiday)
);

-- Вход через VK ID и Яндекс ID: внешний аккаунт → игрок.
CREATE TABLE IF NOT EXISTS user_identities (
  provider VARCHAR(16) NOT NULL,
  subject VARCHAR(64) NOT NULL,
  user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  PRIMARY KEY (provider, subject)
);
CREATE INDEX IF NOT EXISTS idx_user_identities_user ON user_identities (user_id);

-- Эмуляция оплаты целиком: способ, причина отказа, возвраты и чеки (54-ФЗ, в эмуляторе — не фискальные).
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS method VARCHAR(12);
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS fail_reason VARCHAR(120);
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS refund_status VARCHAR(12);
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS refund_reason VARCHAR(300);
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS refund_note VARCHAR(300);
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS refund_amount_kop INT;
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS refund_requested_at TIMESTAMPTZ;
ALTER TABLE shop_orders ADD COLUMN IF NOT EXISTS refunded_at TIMESTAMPTZ;
CREATE INDEX IF NOT EXISTS idx_shop_orders_refund ON shop_orders (refund_status) WHERE refund_status IS NOT NULL;

CREATE TABLE IF NOT EXISTS shop_receipts (
  id BIGSERIAL PRIMARY KEY,
  order_id UUID NOT NULL REFERENCES shop_orders(id),
  kind VARCHAR(16) NOT NULL CHECK (kind IN ('income', 'income_return')),
  amount_kop INT NOT NULL,
  email VARCHAR(190),
  payload JSONB NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (order_id, kind)
);

