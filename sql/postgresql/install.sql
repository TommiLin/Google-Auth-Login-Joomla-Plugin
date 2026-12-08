CREATE TABLE IF NOT EXISTS "#__googleauth_identities" (
  "user_id" integer NOT NULL PRIMARY KEY,
  "google_sub" varchar(255) COLLATE "C" NOT NULL UNIQUE,
  "consent_record" text NOT NULL,
  "welcome_count" integer NOT NULL DEFAULT 0,
  "legacy_user" smallint NOT NULL DEFAULT 0
);
