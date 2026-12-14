--
-- PostgreSQL database dump
--

\restrict DFU5XPmuidzGwWWM1cUTZdEXXTC7uwEojj9XNrm2JyHoIdzT1aXSOruFGP72Ala

-- Dumped from database version 17.12 (Ubuntu 17.12-1.pgdg24.04+1)
-- Dumped by pg_dump version 18.7 (Ubuntu 18.7-1.pgdg24.04+2)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: admin_users; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.admin_users (
    id bigint NOT NULL,
    email character varying(255) NOT NULL,
    role character varying(255) DEFAULT 'viewer'::character varying NOT NULL,
    permissions text,
    name character varying(255) NOT NULL,
    google_id character varying(255),
    avatar text,
    is_active boolean DEFAULT true NOT NULL,
    last_login_at timestamp(0) without time zone,
    remember_token character varying(100),
    dashboard_period character varying(20) DEFAULT '7'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    dashboard_period_preference character varying(20) DEFAULT '7days'::character varying,
    CONSTRAINT admin_users_role_check CHECK (((role)::text = ANY ((ARRAY['super_admin'::character varying, 'admin'::character varying, 'viewer'::character varying])::text[])))
);


--
-- Name: admin_users_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.admin_users_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: admin_users_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.admin_users_id_seq OWNED BY public.admin_users.id;


--
-- Name: antispam_systems; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.antispam_systems (
    id bigint NOT NULL,
    name character varying(50) NOT NULL,
    display_name character varying(100) NOT NULL,
    description text,
    header_patterns text,
    mx_patterns text,
    is_custom boolean DEFAULT false,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: antispam_systems_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.antispam_systems_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: antispam_systems_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.antispam_systems_id_seq OWNED BY public.antispam_systems.id;


--
-- Name: email_account_antispam; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_account_antispam (
    id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    antispam_system_id bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    detected_at timestamp(0) without time zone
);


--
-- Name: email_account_antispam_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_account_antispam_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_account_antispam_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_account_antispam_id_seq OWNED BY public.email_account_antispam.id;


--
-- Name: email_account_failures; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_account_failures (
    id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    error_type character varying(50) DEFAULT 'connection'::character varying,
    error_message text,
    failure_count integer DEFAULT 1,
    retry_after timestamp(0) without time zone,
    last_failure_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: email_account_failures_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_account_failures_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_account_failures_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_account_failures_id_seq OWNED BY public.email_account_failures.id;


--
-- Name: email_accounts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_accounts (
    id bigint NOT NULL,
    email character varying(255) NOT NULL,
    name character varying(255),
    provider character varying(255) DEFAULT 'imap'::character varying NOT NULL,
    email_provider_id bigint,
    account_type character varying(255) DEFAULT 'b2c'::character varying NOT NULL,
    auth_type character varying(255) DEFAULT 'password'::character varying NOT NULL,
    access_token text,
    refresh_token text,
    token_expires_at timestamp(0) without time zone,
    last_token_refresh timestamp(0) without time zone,
    imap_host character varying(255),
    imap_port integer DEFAULT 993 NOT NULL,
    imap_encryption character varying(255) DEFAULT 'ssl'::character varying NOT NULL,
    imap_username character varying(255),
    imap_password text,
    is_active boolean DEFAULT true NOT NULL,
    is_authenticated boolean DEFAULT false NOT NULL,
    connection_status character varying(255) DEFAULT 'unknown'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    oauth_token text,
    oauth_refresh_token text,
    oauth_expires_at timestamp(0) without time zone,
    password text,
    imap_settings text,
    connection_error text,
    backoff_until timestamp(0) without time zone,
    disabled_at timestamp(0) without time zone,
    disabled_reason text,
    last_connection_check timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    CONSTRAINT email_accounts_account_type_check CHECK (((account_type)::text = ANY ((ARRAY['b2c'::character varying, 'b2b'::character varying])::text[]))),
    CONSTRAINT email_accounts_auth_type_check CHECK (((auth_type)::text = ANY ((ARRAY['oauth'::character varying, 'password'::character varying, 'imap'::character varying])::text[]))),
    CONSTRAINT email_accounts_connection_status_check CHECK (((connection_status)::text = ANY ((ARRAY['success'::character varying, 'failed'::character varying, 'error'::character varying, 'connecting'::character varying, 'unknown'::character varying])::text[]))),
    CONSTRAINT email_accounts_imap_encryption_check CHECK (((imap_encryption)::text = ANY ((ARRAY['ssl'::character varying, 'tls'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT email_accounts_provider_check CHECK (((provider)::text = ANY ((ARRAY['gmail'::character varying, 'outlook'::character varying, 'yahoo'::character varying, 'imap'::character varying])::text[])))
);


--
-- Name: email_accounts_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_accounts_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_accounts_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_accounts_id_seq OWNED BY public.email_accounts.id;


--
-- Name: email_connection_tracking; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_connection_tracking (
    id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    connections_count integer DEFAULT 0 NOT NULL,
    last_connection_at timestamp(0) without time zone,
    backoff_until timestamp(0) without time zone,
    last_error character varying(255),
    hour_started_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: email_connection_tracking_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_connection_tracking_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_connection_tracking_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_connection_tracking_id_seq OWNED BY public.email_connection_tracking.id;


--
-- Name: email_folder_mappings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_folder_mappings (
    id bigint NOT NULL,
    email_account_id bigint,
    email_provider_id bigint NOT NULL,
    folder_name character varying(100) NOT NULL,
    display_name character varying(100),
    is_additional_inbox boolean DEFAULT false,
    sort_order integer DEFAULT 0,
    folder_type character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT email_folder_mappings_folder_type_check CHECK (((folder_type)::text = ANY ((ARRAY['inbox'::character varying, 'spam'::character varying, 'promotions'::character varying, 'updates'::character varying, 'social'::character varying, 'forums'::character varying, 'additional_inbox'::character varying, 'other'::character varying])::text[])))
);


--
-- Name: email_folder_mappings_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_folder_mappings_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_folder_mappings_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_folder_mappings_id_seq OWNED BY public.email_folder_mappings.id;


--
-- Name: email_processing_metrics; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_processing_metrics (
    id bigint NOT NULL,
    metric_date date NOT NULL,
    metric_hour smallint NOT NULL,
    total_tests integer DEFAULT 0 NOT NULL,
    total_emails_processed integer DEFAULT 0 NOT NULL,
    total_emails_found integer DEFAULT 0 NOT NULL,
    avg_processing_time numeric(8,2),
    oauth_refreshes integer DEFAULT 0 NOT NULL,
    oauth_failures integer DEFAULT 0 NOT NULL,
    connection_errors integer DEFAULT 0 NOT NULL,
    inbox_placements integer DEFAULT 0 NOT NULL,
    spam_placements integer DEFAULT 0 NOT NULL,
    promotions_placements integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: email_processing_metrics_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_processing_metrics_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_processing_metrics_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_processing_metrics_id_seq OWNED BY public.email_processing_metrics.id;


--
-- Name: email_processing_runs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_processing_runs (
    id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    run_id character varying(36) NOT NULL,
    started_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    completed_at timestamp(0) without time zone,
    duration_seconds numeric(8,2),
    emails_found integer DEFAULT 0,
    emails_processed integer DEFAULT 0,
    errors_count integer DEFAULT 0,
    status character varying(20) DEFAULT 'running'::character varying,
    error_details text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: email_processing_runs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_processing_runs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_processing_runs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_processing_runs_id_seq OWNED BY public.email_processing_runs.id;


--
-- Name: email_provider_patterns_old; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_provider_patterns_old (
    id bigint NOT NULL,
    provider_id bigint NOT NULL,
    pattern character varying(255) NOT NULL,
    pattern_type character varying(255) DEFAULT 'domain'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT email_provider_patterns_old_pattern_type_check CHECK (((pattern_type)::text = ANY ((ARRAY['domain'::character varying, 'mx'::character varying, 'regex'::character varying])::text[])))
);


--
-- Name: email_provider_patterns_old_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_provider_patterns_old_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_provider_patterns_old_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_provider_patterns_old_id_seq OWNED BY public.email_provider_patterns_old.id;


--
-- Name: email_providers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_providers (
    id bigint NOT NULL,
    name character varying(50) NOT NULL,
    display_name character varying(100) NOT NULL,
    description text,
    provider_type character varying(255) DEFAULT 'b2c'::character varying NOT NULL,
    is_valid boolean DEFAULT true NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    detection_priority integer DEFAULT 100 NOT NULL,
    imap_host character varying(255),
    imap_port integer DEFAULT 993 NOT NULL,
    imap_encryption character varying(255) DEFAULT 'ssl'::character varying NOT NULL,
    validate_cert boolean DEFAULT true NOT NULL,
    supports_oauth boolean DEFAULT false NOT NULL,
    oauth_provider character varying(50),
    max_connections_per_hour integer DEFAULT 60 NOT NULL,
    max_checks_per_connection integer DEFAULT 100 NOT NULL,
    connection_backoff_minutes integer DEFAULT 30 NOT NULL,
    supports_idle boolean DEFAULT false NOT NULL,
    check_intervals text,
    domains text,
    mx_patterns text,
    requires_app_password boolean DEFAULT false NOT NULL,
    instructions text,
    notes text,
    logo_url character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    country character varying(2),
    CONSTRAINT email_providers_imap_encryption_check CHECK (((imap_encryption)::text = ANY ((ARRAY['ssl'::character varying, 'tls'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT email_providers_provider_type_check CHECK (((provider_type)::text = ANY ((ARRAY['b2c'::character varying, 'b2b'::character varying, 'custom'::character varying, 'temporary'::character varying, 'blacklisted'::character varying, 'discontinued'::character varying])::text[])))
);


--
-- Name: email_providers_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_providers_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_providers_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_providers_id_seq OWNED BY public.email_providers.id;


--
-- Name: email_providers_old; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_providers_old (
    id bigint NOT NULL,
    name character varying(50) NOT NULL,
    display_name character varying(100) NOT NULL,
    provider_type character varying(50) NOT NULL,
    type character varying(50),
    is_valid boolean DEFAULT true,
    mx_patterns text,
    notes text,
    detection_priority integer DEFAULT 100,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: email_providers_old_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_providers_old_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_providers_old_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_providers_old_id_seq OWNED BY public.email_providers_old.id;


--
-- Name: email_verifications; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_verifications (
    id bigint NOT NULL,
    email character varying(255) NOT NULL,
    code character varying(6) NOT NULL,
    ip_address character varying(45) NOT NULL,
    session_token character varying(64),
    expires_at timestamp(0) without time zone NOT NULL,
    verified_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    identifier text,
    visitor_ip character varying(45)
);


--
-- Name: email_verifications_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.email_verifications_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: email_verifications_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.email_verifications_id_seq OWNED BY public.email_verifications.id;


--
-- Name: failed_jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.failed_jobs (
    id bigint NOT NULL,
    uuid character varying(255) NOT NULL,
    connection text NOT NULL,
    queue text NOT NULL,
    payload text NOT NULL,
    exception text NOT NULL,
    failed_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.failed_jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.failed_jobs_id_seq OWNED BY public.failed_jobs.id;


--
-- Name: filter_rules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.filter_rules (
    id bigint NOT NULL,
    type character varying(255) NOT NULL,
    value character varying(255) NOT NULL,
    action character varying(255) DEFAULT 'block'::character varying NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    description text,
    options text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT filter_rules_action_check CHECK (((action)::text = ANY ((ARRAY['block'::character varying, 'allow'::character varying])::text[]))),
    CONSTRAINT filter_rules_type_check CHECK (((type)::text = ANY ((ARRAY['ip'::character varying, 'domain'::character varying, 'mx'::character varying, 'email_pattern'::character varying])::text[])))
);


--
-- Name: filter_rules_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.filter_rules_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: filter_rules_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.filter_rules_id_seq OWNED BY public.filter_rules.id;


--
-- Name: imap_providers_old; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.imap_providers_old (
    id bigint NOT NULL,
    name character varying(50) NOT NULL,
    display_name character varying(100) NOT NULL,
    description text,
    imap_host character varying(255) NOT NULL,
    imap_port integer DEFAULT 993 NOT NULL,
    encryption character varying(255) DEFAULT 'ssl'::character varying,
    validate_cert boolean DEFAULT true,
    common_domains text,
    imap_encryption character varying(255) DEFAULT 'ssl'::character varying NOT NULL,
    smtp_host character varying(255),
    smtp_port integer DEFAULT 587,
    smtp_encryption character varying(255) DEFAULT 'tls'::character varying,
    requires_app_password boolean DEFAULT false NOT NULL,
    instructions text,
    domains text,
    mx_patterns text,
    is_active boolean DEFAULT true NOT NULL,
    supports_oauth boolean DEFAULT false NOT NULL,
    oauth_provider character varying(50),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT imap_providers_old_encryption_check CHECK (((encryption)::text = ANY ((ARRAY['ssl'::character varying, 'tls'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT imap_providers_old_imap_encryption_check CHECK (((imap_encryption)::text = ANY ((ARRAY['ssl'::character varying, 'tls'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT imap_providers_old_smtp_encryption_check CHECK (((smtp_encryption)::text = ANY ((ARRAY['ssl'::character varying, 'tls'::character varying, 'none'::character varying])::text[])))
);


--
-- Name: imap_providers_old_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.imap_providers_old_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: imap_providers_old_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.imap_providers_old_id_seq OWNED BY public.imap_providers_old.id;


--
-- Name: jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.jobs (
    id bigint NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    attempts smallint NOT NULL,
    reserved_at integer,
    available_at integer NOT NULL,
    created_at integer NOT NULL
);


--
-- Name: jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.jobs_id_seq OWNED BY public.jobs.id;


--
-- Name: migrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.migrations (
    id integer NOT NULL,
    migration character varying(255) NOT NULL,
    batch integer NOT NULL
);


--
-- Name: migrations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.migrations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: migrations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;


--
-- Name: pending_email_checks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.pending_email_checks (
    id bigint NOT NULL,
    test_id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    message_id character varying(255) NOT NULL,
    check_count integer DEFAULT 0 NOT NULL,
    next_check_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone NOT NULL
);


--
-- Name: pending_email_checks_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.pending_email_checks_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: pending_email_checks_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.pending_email_checks_id_seq OWNED BY public.pending_email_checks.id;


--
-- Name: test_email_accounts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.test_email_accounts (
    id bigint NOT NULL,
    test_id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    email_received boolean DEFAULT false NOT NULL,
    received_at timestamp(0) without time zone,
    last_checked_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    check_error character varying(255)
);


--
-- Name: test_email_accounts_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.test_email_accounts_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: test_email_accounts_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.test_email_accounts_id_seq OWNED BY public.test_email_accounts.id;


--
-- Name: test_metrics_history; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.test_metrics_history (
    id bigint NOT NULL,
    metric_date date NOT NULL,
    total_tests integer DEFAULT 0 NOT NULL,
    completed_tests integer DEFAULT 0 NOT NULL,
    pending_tests integer DEFAULT 0 NOT NULL,
    in_progress_tests integer DEFAULT 0 NOT NULL,
    timeout_tests integer DEFAULT 0 NOT NULL,
    inbox_count integer DEFAULT 0 NOT NULL,
    spam_count integer DEFAULT 0 NOT NULL,
    total_emails integer DEFAULT 0 NOT NULL,
    inbox_rate numeric(5,2) DEFAULT 0.00 NOT NULL,
    spam_rate numeric(5,2) DEFAULT 0.00 NOT NULL,
    completion_rate numeric(5,2) DEFAULT 0.00 NOT NULL,
    timeout_rate numeric(5,2) DEFAULT 0.00 NOT NULL,
    unique_visitors integer DEFAULT 0 NOT NULL,
    provider_stats text,
    audience_stats text,
    hourly_distribution text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: test_metrics_history_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.test_metrics_history_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: test_metrics_history_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.test_metrics_history_id_seq OWNED BY public.test_metrics_history.id;


--
-- Name: test_results; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.test_results (
    id bigint NOT NULL,
    test_id bigint NOT NULL,
    email_account_id bigint NOT NULL,
    message_id character varying(255),
    from_email character varying(255) NOT NULL,
    from_name character varying(255),
    subject character varying(500) NOT NULL,
    body_preview text,
    placement character varying(255) DEFAULT 'inbox'::character varying,
    folder_name character varying(100) NOT NULL,
    spf_result character varying(255),
    dkim_result character varying(255),
    dmarc_result character varying(255),
    bimi_present boolean DEFAULT false,
    sending_ip character varying(45),
    sending_hostname character varying(255),
    reverse_dns_valid boolean,
    blacklist_results text,
    spam_filters_detected text,
    spam_scores text,
    spam_report text,
    suspicious_links text,
    has_attachments boolean DEFAULT false,
    size_bytes integer NOT NULL,
    raw_headers text NOT NULL,
    raw_email text,
    email_date timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT test_results_dkim_result_check CHECK (((dkim_result)::text = ANY ((ARRAY['pass'::character varying, 'fail'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT test_results_dmarc_result_check CHECK (((dmarc_result)::text = ANY ((ARRAY['pass'::character varying, 'fail'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT test_results_placement_check CHECK (((placement)::text = ANY ((ARRAY['inbox'::character varying, 'spam'::character varying, 'promotions'::character varying, 'social'::character varying, 'updates'::character varying, 'forums'::character varying, 'other'::character varying])::text[]))),
    CONSTRAINT test_results_spf_result_check CHECK (((spf_result)::text = ANY ((ARRAY['pass'::character varying, 'fail'::character varying, 'softfail'::character varying, 'neutral'::character varying, 'none'::character varying, 'temperror'::character varying, 'permerror'::character varying])::text[])))
);


--
-- Name: test_results_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.test_results_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: test_results_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.test_results_id_seq OWNED BY public.test_results.id;


--
-- Name: tests; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tests (
    id bigint NOT NULL,
    unique_id character varying(10) NOT NULL,
    visitor_email character varying(255) NOT NULL,
    visitor_ip character varying(45) NOT NULL,
    language character varying(2) DEFAULT 'fr'::character varying NOT NULL,
    test_type character varying(255) DEFAULT 'standard'::character varying NOT NULL,
    specific_target character varying(255),
    audience_type character varying(255) DEFAULT 'b2c'::character varying,
    expected_emails integer DEFAULT 25 NOT NULL,
    received_emails integer DEFAULT 0 NOT NULL,
    status character varying(255) DEFAULT 'pending'::character varying,
    timeout_at timestamp(0) without time zone NOT NULL,
    expires_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    session_token text,
    language_preference character varying(10) DEFAULT 'en'::character varying,
    sending_domain character varying(255),
    domain_analysis jsonb,
    domain_analyzed_at timestamp(0) without time zone,
    marketing_consent boolean DEFAULT false NOT NULL,
    marketing_consent_at timestamp(0) without time zone,
    spam_alert_sent_at timestamp(0) without time zone,
    spam_alert_slack_ts character varying(32),
    hubspot_contact_id character varying(32),
    hubspot_domain_contact_id character varying(32),
    CONSTRAINT tests_audience_type_check CHECK (((audience_type)::text = ANY ((ARRAY['b2c'::character varying, 'b2b'::character varying, 'mixed'::character varying])::text[]))),
    CONSTRAINT tests_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'in_progress'::character varying, 'completed'::character varying, 'timeout'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT tests_test_type_check CHECK (((test_type)::text = ANY ((ARRAY['standard'::character varying, 'specific_provider'::character varying, 'specific_antispam'::character varying])::text[])))
);


--
-- Name: tests_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.tests_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: tests_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.tests_id_seq OWNED BY public.tests.id;


--
-- Name: trusted_devices; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.trusted_devices (
    id bigint NOT NULL,
    email character varying(255) NOT NULL,
    token character varying(64) NOT NULL,
    device_name character varying(255),
    browser character varying(255),
    platform character varying(255),
    ip_address character varying(45) NOT NULL,
    last_used_at timestamp(0) without time zone NOT NULL,
    session_started_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: trusted_devices_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.trusted_devices_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: trusted_devices_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.trusted_devices_id_seq OWNED BY public.trusted_devices.id;


--
-- Name: marketing_consents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketing_consents (
    id bigint NOT NULL,
    email character varying(255) NOT NULL,
    consent_text text NOT NULL,
    language character varying(2) NOT NULL,
    source character varying(100) NOT NULL,
    ip_address character varying(45),
    consented_at timestamp(0) without time zone NOT NULL,
    withdrawn_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


CREATE SEQUENCE public.marketing_consents_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.marketing_consents_id_seq OWNED BY public.marketing_consents.id;

ALTER TABLE ONLY public.marketing_consents ALTER COLUMN id SET DEFAULT nextval('public.marketing_consents_id_seq'::regclass);

ALTER TABLE ONLY public.marketing_consents
    ADD CONSTRAINT marketing_consents_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.marketing_consents
    ADD CONSTRAINT marketing_consents_email_unique UNIQUE (email);


--
-- Name: personal_access_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.personal_access_tokens (
    id bigint NOT NULL,
    tokenable_type character varying(255) NOT NULL,
    tokenable_id bigint NOT NULL,
    name character varying(255) NOT NULL,
    token character varying(64) NOT NULL,
    abilities text,
    last_used_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


CREATE SEQUENCE public.personal_access_tokens_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.personal_access_tokens_id_seq OWNED BY public.personal_access_tokens.id;

ALTER TABLE ONLY public.personal_access_tokens ALTER COLUMN id SET DEFAULT nextval('public.personal_access_tokens_id_seq'::regclass);

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_token_unique UNIQUE (token);

CREATE INDEX personal_access_tokens_tokenable_type_tokenable_id_index ON public.personal_access_tokens USING btree (tokenable_type, tokenable_id);

--
-- Name: user_preferences; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_preferences (
    id bigint NOT NULL,
    email character varying(255) NOT NULL,
    language character varying(2) DEFAULT 'fr'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: user_preferences_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.user_preferences_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: user_preferences_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.user_preferences_id_seq OWNED BY public.user_preferences.id;


--
-- Name: verification_rate_limits; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.verification_rate_limits (
    id bigint NOT NULL,
    identifier character varying(255) NOT NULL,
    type character varying(20) NOT NULL,
    attempts integer DEFAULT 0 NOT NULL,
    reset_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: verification_rate_limits_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.verification_rate_limits_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: verification_rate_limits_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.verification_rate_limits_id_seq OWNED BY public.verification_rate_limits.id;


--
-- Name: admin_users id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.admin_users ALTER COLUMN id SET DEFAULT nextval('public.admin_users_id_seq'::regclass);


--
-- Name: antispam_systems id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.antispam_systems ALTER COLUMN id SET DEFAULT nextval('public.antispam_systems_id_seq'::regclass);


--
-- Name: email_account_antispam id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_account_antispam ALTER COLUMN id SET DEFAULT nextval('public.email_account_antispam_id_seq'::regclass);


--
-- Name: email_account_failures id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_account_failures ALTER COLUMN id SET DEFAULT nextval('public.email_account_failures_id_seq'::regclass);


--
-- Name: email_accounts id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_accounts ALTER COLUMN id SET DEFAULT nextval('public.email_accounts_id_seq'::regclass);


--
-- Name: email_connection_tracking id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_connection_tracking ALTER COLUMN id SET DEFAULT nextval('public.email_connection_tracking_id_seq'::regclass);


--
-- Name: email_folder_mappings id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_folder_mappings ALTER COLUMN id SET DEFAULT nextval('public.email_folder_mappings_id_seq'::regclass);


--
-- Name: email_processing_metrics id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_processing_metrics ALTER COLUMN id SET DEFAULT nextval('public.email_processing_metrics_id_seq'::regclass);


--
-- Name: email_processing_runs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_processing_runs ALTER COLUMN id SET DEFAULT nextval('public.email_processing_runs_id_seq'::regclass);


--
-- Name: email_provider_patterns_old id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_provider_patterns_old ALTER COLUMN id SET DEFAULT nextval('public.email_provider_patterns_old_id_seq'::regclass);


--
-- Name: email_providers id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_providers ALTER COLUMN id SET DEFAULT nextval('public.email_providers_id_seq'::regclass);


--
-- Name: email_providers_old id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_providers_old ALTER COLUMN id SET DEFAULT nextval('public.email_providers_old_id_seq'::regclass);


--
-- Name: email_verifications id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_verifications ALTER COLUMN id SET DEFAULT nextval('public.email_verifications_id_seq'::regclass);


--
-- Name: failed_jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs ALTER COLUMN id SET DEFAULT nextval('public.failed_jobs_id_seq'::regclass);


--
-- Name: filter_rules id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.filter_rules ALTER COLUMN id SET DEFAULT nextval('public.filter_rules_id_seq'::regclass);


--
-- Name: imap_providers_old id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.imap_providers_old ALTER COLUMN id SET DEFAULT nextval('public.imap_providers_old_id_seq'::regclass);


--
-- Name: jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs ALTER COLUMN id SET DEFAULT nextval('public.jobs_id_seq'::regclass);


--
-- Name: migrations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations ALTER COLUMN id SET DEFAULT nextval('public.migrations_id_seq'::regclass);


--
-- Name: pending_email_checks id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pending_email_checks ALTER COLUMN id SET DEFAULT nextval('public.pending_email_checks_id_seq'::regclass);


--
-- Name: test_email_accounts id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_email_accounts ALTER COLUMN id SET DEFAULT nextval('public.test_email_accounts_id_seq'::regclass);


--
-- Name: test_metrics_history id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_metrics_history ALTER COLUMN id SET DEFAULT nextval('public.test_metrics_history_id_seq'::regclass);


--
-- Name: test_results id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_results ALTER COLUMN id SET DEFAULT nextval('public.test_results_id_seq'::regclass);


--
-- Name: tests id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tests ALTER COLUMN id SET DEFAULT nextval('public.tests_id_seq'::regclass);


--
-- Name: trusted_devices id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.trusted_devices ALTER COLUMN id SET DEFAULT nextval('public.trusted_devices_id_seq'::regclass);


--
-- Name: user_preferences id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_preferences ALTER COLUMN id SET DEFAULT nextval('public.user_preferences_id_seq'::regclass);


--
-- Name: verification_rate_limits id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.verification_rate_limits ALTER COLUMN id SET DEFAULT nextval('public.verification_rate_limits_id_seq'::regclass);


--
-- Name: admin_users admin_users_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.admin_users
    ADD CONSTRAINT admin_users_pkey PRIMARY KEY (id);


--
-- Name: antispam_systems antispam_systems_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.antispam_systems
    ADD CONSTRAINT antispam_systems_pkey PRIMARY KEY (id);


--
-- Name: email_account_antispam email_account_antispam_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_account_antispam
    ADD CONSTRAINT email_account_antispam_pkey PRIMARY KEY (id);


--
-- Name: email_account_failures email_account_failures_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_account_failures
    ADD CONSTRAINT email_account_failures_pkey PRIMARY KEY (id);


--
-- Name: email_accounts email_accounts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_accounts
    ADD CONSTRAINT email_accounts_pkey PRIMARY KEY (id);


--
-- Name: email_connection_tracking email_connection_tracking_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_connection_tracking
    ADD CONSTRAINT email_connection_tracking_pkey PRIMARY KEY (id);


--
-- Name: email_folder_mappings email_folder_mappings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_folder_mappings
    ADD CONSTRAINT email_folder_mappings_pkey PRIMARY KEY (id);


--
-- Name: email_processing_metrics email_processing_metrics_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_processing_metrics
    ADD CONSTRAINT email_processing_metrics_pkey PRIMARY KEY (id);


--
-- Name: email_processing_runs email_processing_runs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_processing_runs
    ADD CONSTRAINT email_processing_runs_pkey PRIMARY KEY (id);


--
-- Name: email_provider_patterns_old email_provider_patterns_old_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_provider_patterns_old
    ADD CONSTRAINT email_provider_patterns_old_pkey PRIMARY KEY (id);


--
-- Name: email_providers_old email_providers_old_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_providers_old
    ADD CONSTRAINT email_providers_old_pkey PRIMARY KEY (id);


--
-- Name: email_providers email_providers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_providers
    ADD CONSTRAINT email_providers_pkey PRIMARY KEY (id);


--
-- Name: email_verifications email_verifications_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_verifications
    ADD CONSTRAINT email_verifications_pkey PRIMARY KEY (id);


--
-- Name: failed_jobs failed_jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_pkey PRIMARY KEY (id);


--
-- Name: filter_rules filter_rules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.filter_rules
    ADD CONSTRAINT filter_rules_pkey PRIMARY KEY (id);


--
-- Name: imap_providers_old imap_providers_old_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.imap_providers_old
    ADD CONSTRAINT imap_providers_old_pkey PRIMARY KEY (id);


--
-- Name: jobs jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs
    ADD CONSTRAINT jobs_pkey PRIMARY KEY (id);


--
-- Name: migrations migrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations
    ADD CONSTRAINT migrations_pkey PRIMARY KEY (id);


--
-- Name: pending_email_checks pending_email_checks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pending_email_checks
    ADD CONSTRAINT pending_email_checks_pkey PRIMARY KEY (id);


--
-- Name: test_email_accounts test_email_accounts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_email_accounts
    ADD CONSTRAINT test_email_accounts_pkey PRIMARY KEY (id);


--
-- Name: test_metrics_history test_metrics_history_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_metrics_history
    ADD CONSTRAINT test_metrics_history_pkey PRIMARY KEY (id);


--
-- Name: test_results test_results_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_results
    ADD CONSTRAINT test_results_pkey PRIMARY KEY (id);


--
-- Name: tests tests_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tests
    ADD CONSTRAINT tests_pkey PRIMARY KEY (id);


--
-- Name: trusted_devices trusted_devices_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.trusted_devices
    ADD CONSTRAINT trusted_devices_pkey PRIMARY KEY (id);


--
-- Name: user_preferences user_preferences_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_preferences
    ADD CONSTRAINT user_preferences_pkey PRIMARY KEY (id);


--
-- Name: verification_rate_limits verification_rate_limits_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.verification_rate_limits
    ADD CONSTRAINT verification_rate_limits_pkey PRIMARY KEY (id);


--
-- Name: 0464c3acc7a4b2e302b2_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX "0464c3acc7a4b2e302b2_idx" ON public.pending_email_checks USING btree (test_id, email_account_id);


--
-- Name: 245994b1c5e72dfd2771_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX "245994b1c5e72dfd2771_idx" ON public.pending_email_checks USING btree (test_id, email_account_id);


--
-- Name: 7a1e9e9888fa1d1292c3_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX "7a1e9e9888fa1d1292c3_idx" ON public.verification_rate_limits USING btree (identifier, type);


--
-- Name: 9186808c7764ba418cd7_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX "9186808c7764ba418cd7_idx" ON public.pending_email_checks USING btree (email_account_id, next_check_at);


--
-- Name: 9940af407eb13f5f735c_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX "9940af407eb13f5f735c_idx" ON public.test_email_accounts USING btree (test_id, email_account_id);


--
-- Name: 9bc7cb329748192b3250_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX "9bc7cb329748192b3250_idx" ON public.email_folder_mappings USING btree (email_provider_id);


--
-- Name: a85ae450d10a3c11d6fe_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX a85ae450d10a3c11d6fe_idx ON public.verification_rate_limits USING btree (reset_at);


--
-- Name: a8c6b282ca834fbf0749_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX a8c6b282ca834fbf0749_idx ON public.email_folder_mappings USING btree (folder_type);


--
-- Name: admin_users_admin_users_email_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX admin_users_admin_users_email_index ON public.admin_users USING btree (email);


--
-- Name: admin_users_admin_users_email_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX admin_users_admin_users_email_unique ON public.admin_users USING btree (email);


--
-- Name: admin_users_admin_users_google_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX admin_users_admin_users_google_id_index ON public.admin_users USING btree (google_id);


--
-- Name: admin_users_admin_users_google_id_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX admin_users_admin_users_google_id_unique ON public.admin_users USING btree (google_id);


--
-- Name: admin_users_admin_users_role_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX admin_users_admin_users_role_index ON public.admin_users USING btree (role);


--
-- Name: antispam_systems_antispam_systems_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX antispam_systems_antispam_systems_name_unique ON public.antispam_systems USING btree (name);


--
-- Name: c39d8061c97161227d83_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX c39d8061c97161227d83_idx ON public.email_connection_tracking USING btree (email_account_id, hour_started_at);


--
-- Name: cdaa1043862138afd652_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cdaa1043862138afd652_idx ON public.test_email_accounts USING btree (email_account_id);


--
-- Name: d4191ea002db96847d9b_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX d4191ea002db96847d9b_idx ON public.test_email_accounts USING btree (test_id, email_received);


--
-- Name: email_account_antispam_email_account_antispam_account_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_account_antispam_email_account_antispam_account_index ON public.email_account_antispam USING btree (email_account_id);


--
-- Name: email_account_antispam_email_account_antispam_system_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_account_antispam_email_account_antispam_system_index ON public.email_account_antispam USING btree (antispam_system_id);


--
-- Name: email_account_antispam_email_account_antispam_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX email_account_antispam_email_account_antispam_unique ON public.email_account_antispam USING btree (email_account_id, antispam_system_id);


--
-- Name: email_account_failures_idx_email_account_retry; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_account_failures_idx_email_account_retry ON public.email_account_failures USING btree (email_account_id, retry_after);


--
-- Name: email_account_failures_idx_retry_after; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_account_failures_idx_retry_after ON public.email_account_failures USING btree (retry_after);


--
-- Name: email_accounts_email_accounts_account_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_accounts_email_accounts_account_type_index ON public.email_accounts USING btree (account_type);


--
-- Name: email_accounts_email_accounts_deleted_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_accounts_email_accounts_deleted_at_index ON public.email_accounts USING btree (deleted_at);


--
-- Name: email_accounts_email_accounts_email_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX email_accounts_email_accounts_email_unique ON public.email_accounts USING btree (email);


--
-- Name: email_accounts_email_accounts_is_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_accounts_email_accounts_is_active_index ON public.email_accounts USING btree (is_active);


--
-- Name: email_accounts_email_accounts_provider_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_accounts_email_accounts_provider_index ON public.email_accounts USING btree (provider);


--
-- Name: email_processing_metrics_metrics_date_hour_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX email_processing_metrics_metrics_date_hour_unique ON public.email_processing_metrics USING btree (metric_date, metric_hour);


--
-- Name: email_processing_metrics_metrics_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_processing_metrics_metrics_date_index ON public.email_processing_metrics USING btree (metric_date);


--
-- Name: email_processing_runs_idx_email_account_id; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_processing_runs_idx_email_account_id ON public.email_processing_runs USING btree (email_account_id);


--
-- Name: email_processing_runs_idx_run_id; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_processing_runs_idx_run_id ON public.email_processing_runs USING btree (run_id);


--
-- Name: email_processing_runs_idx_started_at; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_processing_runs_idx_started_at ON public.email_processing_runs USING btree (started_at);


--
-- Name: email_provider_patterns_old_idx_pattern_type; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_provider_patterns_old_idx_pattern_type ON public.email_provider_patterns_old USING btree (pattern_type);


--
-- Name: email_provider_patterns_old_idx_provider_id; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_provider_patterns_old_idx_provider_id ON public.email_provider_patterns_old USING btree (provider_id);


--
-- Name: email_providers_email_providers_new_is_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_providers_email_providers_new_is_active_index ON public.email_providers USING btree (is_active);


--
-- Name: email_providers_email_providers_new_name_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_providers_email_providers_new_name_index ON public.email_providers USING btree (name);


--
-- Name: email_providers_email_providers_new_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX email_providers_email_providers_new_name_unique ON public.email_providers USING btree (name);


--
-- Name: email_providers_email_providers_new_provider_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_providers_email_providers_new_provider_type_index ON public.email_providers USING btree (provider_type);


--
-- Name: email_providers_old_email_providers_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX email_providers_old_email_providers_name_unique ON public.email_providers_old USING btree (name);


--
-- Name: email_verifications_email_verifications_email_code_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_verifications_email_verifications_email_code_index ON public.email_verifications USING btree (email, code);


--
-- Name: email_verifications_email_verifications_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_verifications_email_verifications_expires_at_index ON public.email_verifications USING btree (expires_at);


--
-- Name: email_verifications_email_verifications_session_token_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_verifications_email_verifications_session_token_index ON public.email_verifications USING btree (session_token);


--
-- Name: failed_jobs_failed_jobs_uuid_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX failed_jobs_failed_jobs_uuid_unique ON public.failed_jobs USING btree (uuid);


--
-- Name: filter_rules_filter_rules_type_is_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX filter_rules_filter_rules_type_is_active_index ON public.filter_rules USING btree (type, is_active);


--
-- Name: filter_rules_filter_rules_value_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX filter_rules_filter_rules_value_index ON public.filter_rules USING btree (value);


--
-- Name: imap_providers_old_imap_providers_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX imap_providers_old_imap_providers_name_unique ON public.imap_providers_old USING btree (name);


--
-- Name: jobs_jobs_queue_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX jobs_jobs_queue_index ON public.jobs USING btree (queue);


--
-- Name: test_metrics_history_test_metrics_history_metric_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_metrics_history_test_metrics_history_metric_date_index ON public.test_metrics_history USING btree (metric_date);


--
-- Name: test_metrics_history_test_metrics_history_metric_date_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX test_metrics_history_test_metrics_history_metric_date_unique ON public.test_metrics_history USING btree (metric_date);


--
-- Name: test_results_test_results_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_results_test_results_created_at_index ON public.test_results USING btree (created_at);


--
-- Name: test_results_test_results_email_account_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_results_test_results_email_account_id_index ON public.test_results USING btree (email_account_id);


--
-- Name: test_results_test_results_from_email_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_results_test_results_from_email_index ON public.test_results USING btree (from_email);


--
-- Name: test_results_test_results_message_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_results_test_results_message_id_index ON public.test_results USING btree (message_id);


--
-- Name: test_results_test_results_placement_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_results_test_results_placement_index ON public.test_results USING btree (placement);


--
-- Name: test_results_test_results_test_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX test_results_test_results_test_id_index ON public.test_results USING btree (test_id);


--
-- Name: test_results_test_results_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX test_results_test_results_unique ON public.test_results USING btree (test_id, email_account_id);


--
-- Name: tests_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_created_at_index ON public.tests USING btree (created_at);


--
-- Name: tests_visitor_email_lower_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_visitor_email_lower_index ON public.tests USING btree (lower((visitor_email)::text));


--
-- Name: trusted_devices_email_lower_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX trusted_devices_email_lower_index ON public.trusted_devices USING btree (lower((email)::text));


--
-- Name: email_verifications_email_lower_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX email_verifications_email_lower_index ON public.email_verifications USING btree (lower((email)::text));


--
-- Name: user_preferences_email_lower_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX user_preferences_email_lower_unique ON public.user_preferences USING btree (lower((email)::text));


--
-- Name: tests_sending_domain_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_sending_domain_index ON public.tests USING btree (sending_domain);


--
-- Name: tests_tests_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_tests_expires_at_index ON public.tests USING btree (expires_at);


--
-- Name: tests_tests_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_tests_status_index ON public.tests USING btree (status);


--
-- Name: tests_tests_unique_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_tests_unique_id_index ON public.tests USING btree (unique_id);


--
-- Name: tests_tests_unique_id_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX tests_tests_unique_id_unique ON public.tests USING btree (unique_id);


--
-- Name: tests_tests_visitor_email_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_tests_visitor_email_index ON public.tests USING btree (visitor_email);


--
-- Name: tests_tests_visitor_ip_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tests_tests_visitor_ip_index ON public.tests USING btree (visitor_ip);


--
-- Name: trusted_devices_trusted_devices_email_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX trusted_devices_trusted_devices_email_index ON public.trusted_devices USING btree (email);


--
-- Name: trusted_devices_trusted_devices_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX trusted_devices_trusted_devices_expires_at_index ON public.trusted_devices USING btree (expires_at);


--
-- Name: trusted_devices_trusted_devices_token_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX trusted_devices_trusted_devices_token_index ON public.trusted_devices USING btree (token);


--
-- Name: trusted_devices_trusted_devices_token_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX trusted_devices_trusted_devices_token_unique ON public.trusted_devices USING btree (token);


--
-- Name: email_connection_tracking email_connection_tracking_email_account_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_connection_tracking
    ADD CONSTRAINT email_connection_tracking_email_account_id_foreign FOREIGN KEY (email_account_id) REFERENCES public.email_accounts(id) ON DELETE CASCADE;


--
-- Name: email_account_failures fk_email_account_failures_email_account; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_account_failures
    ADD CONSTRAINT fk_email_account_failures_email_account FOREIGN KEY (email_account_id) REFERENCES public.email_accounts(id) ON DELETE CASCADE;


--
-- Name: email_processing_runs fk_email_processing_runs_email_account; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_processing_runs
    ADD CONSTRAINT fk_email_processing_runs_email_account FOREIGN KEY (email_account_id) REFERENCES public.email_accounts(id) ON DELETE CASCADE;


--
-- Name: pending_email_checks pending_email_checks_email_account_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pending_email_checks
    ADD CONSTRAINT pending_email_checks_email_account_id_foreign FOREIGN KEY (email_account_id) REFERENCES public.email_accounts(id) ON DELETE CASCADE;


--
-- Name: pending_email_checks pending_email_checks_test_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pending_email_checks
    ADD CONSTRAINT pending_email_checks_test_id_foreign FOREIGN KEY (test_id) REFERENCES public.tests(id) ON DELETE CASCADE;


--
-- Name: test_email_accounts test_email_accounts_email_account_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_email_accounts
    ADD CONSTRAINT test_email_accounts_email_account_id_foreign FOREIGN KEY (email_account_id) REFERENCES public.email_accounts(id);


--
-- Name: test_email_accounts test_email_accounts_test_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_email_accounts
    ADD CONSTRAINT test_email_accounts_test_id_foreign FOREIGN KEY (test_id) REFERENCES public.tests(id) ON DELETE CASCADE;


--
-- Name: test_results test_results_test_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.test_results
    ADD CONSTRAINT test_results_test_id_foreign FOREIGN KEY (test_id) REFERENCES public.tests(id) ON DELETE CASCADE;


--
-- PostgreSQL database dump complete
--

\unrestrict DFU5XPmuidzGwWWM1cUTZdEXXTC7uwEojj9XNrm2JyHoIdzT1aXSOruFGP72Ala

--
-- PostgreSQL database dump
--

\restrict 8xpBb63A4ME5xzt85hDqsMiZCZPVaOtWLDSgZ65tvXJTfYEI55anc25uQT3XDD4

-- Dumped from database version 17.12 (Ubuntu 17.12-1.pgdg24.04+1)
-- Dumped by pg_dump version 18.7 (Ubuntu 18.7-1.pgdg24.04+2)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Data for Name: migrations; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.migrations (id, migration, batch) FROM stdin;
1	2014_10_12_000000_create_users_table	1
2	2014_10_12_100000_create_password_reset_tokens_table	1
3	2019_08_19_000000_create_failed_jobs_table	1
4	2019_12_14_000001_create_personal_access_tokens_table	1
5	2024_01_01_000001_create_email_accounts_table	1
6	2024_01_01_000002_create_tests_table	1
7	2024_01_01_000003_create_test_email_accounts_table	1
8	2024_01_01_000004_create_received_emails_table	1
9	2024_01_01_000005_create_rate_limits_table	1
10	2024_01_01_000006_create_admin_users_table	1
11	2024_01_02_000001_add_account_type_to_email_accounts	1
12	2025_01_02_000001_fix_admin_users_google_id	1
13	2025_01_02_000002_fix_admin_users_avatar_column	1
14	2025_01_02_000002_update_audience_type_in_tests	2
15	2025_01_02_000003_add_indexes_to_rate_limits	2
16	2025_01_02_000003_add_remember_token_to_admin_users	2
17	2025_01_02_000004_add_missing_columns_to_email_accounts	2
18	2025_01_02_000005_add_dashboard_period_preference_to_admin_users	2
19	2025_01_03_000001_create_email_verifications_table	2
20	2025_01_03_000002_add_oauth_token_fields_to_email_accounts	2
21	2025_01_03_000002_create_verification_rate_limits_table	2
22	2025_01_03_000003_add_language_preferences_to_tests	2
23	2025_01_03_000010_add_imap_to_auth_type_enum	2
24	2025_01_04_000001_add_imap_to_auth_type_enum	2
25	2025_08_04_170000_consolidate_connection_fields	3
26	2025_08_04_180000_merge_email_and_imap_providers	4
27	2025_08_04_231242_create_test_metrics_history_table	5
28	2025_08_04_232411_fix_email_account_cascade_deletion	6
29	2025_08_05_091308_create_trusted_devices_table	7
30	2025_08_05_add_session_started_at_to_trusted_devices	8
31	2025_08_05_create_filter_rules_table	9
32	2025_08_05_134216_remove_smtp_columns_from_email_providers_table	10
33	2025_08_05_164526_rename_old_tables	10
34	2025_08_05_164827_remove_imap_provider_id_from_email_accounts	11
35	2025_08_05_165836_remove_unused_tables	12
36	2025_01_06_add_backoff_to_email_accounts	13
37	2025_01_06_add_rate_limits_to_email_providers	13
38	2025_01_06_create_email_connection_tracking_table	13
39	2025_08_05_170143_rename_unused_models	13
40	2025_08_05_create_jobs_table	14
41	2025_08_05_add_last_checked_at_to_test_email_accounts	15
42	2025_08_07_add_roles_to_admin_users	16
43	2025_08_08_update_system_super_admins	17
44	2026_09_22_190000_add_domain_analysis_to_tests	18
45	2026_09_23_090000_add_country_to_email_providers	19
46	2026_09_30_120000_add_marketing_consent_to_tests	20
47	2026_10_01_090000_add_spam_alert_to_tests	21
48	2026_10_01_150000_add_hubspot_contact_id_to_tests	22
49	2026_12_03_120000_update_gmx_and_add_proton_providers	23
50	2026_12_04_120000_add_test_id_foreign_key_to_test_results	24
51	2026_12_04_130000_create_marketing_consents_table	25
52	2026_12_04_140000_reset_shared_rate_limit_rows	26
53	2026_12_04_150000_create_missing_personal_access_tokens_table	27
54	2026_12_04_160000_allow_social_placement_on_test_results	28
55	2026_12_04_170000_add_check_error_to_test_email_accounts	29
56	2026_12_04_180000_add_lower_email_and_created_at_indexes	30
57	2026_12_04_190000_make_user_preferences_email_unique_case_insensitive	31
58	2026_12_14_085000_widen_verification_rate_limits_type	32
59	2026_12_14_090000_add_free_mail_domains_to_email_providers	32
60	2026_12_14_100000_add_hubspot_domain_contact_id_to_tests	33
\.


--
-- Name: migrations_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.migrations_id_seq', 60, true);


--
-- PostgreSQL database dump complete
--

\unrestrict 8xpBb63A4ME5xzt85hDqsMiZCZPVaOtWLDSgZ65tvXJTfYEI55anc25uQT3XDD4

