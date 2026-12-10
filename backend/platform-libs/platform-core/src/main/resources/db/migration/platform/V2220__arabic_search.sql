-- Global search (M35): the same normalization for stored text and for what a person types: no tashkeel or tatweel, one
-- form of alef, ya and ta marbuta, Western digits, and punctuation as spaces so that codes split the same way on both sides.
create or replace function platform.search_text(t text) returns text
  language sql immutable parallel safe as $$
  select btrim(regexp_replace(
    translate(
      regexp_replace(lower(coalesce(t, '')), '[ً-ٰٟـ]', '', 'g'),
      'أإآٱىةؤئ٠١٢٣٤٥٦٧٨٩', 'اااايهوي0123456789'),
    '[-_/\\.,:;()+#"''{}<>|&!*@%=?،؛؟\[\]\s]+', ' ', 'g'))
$$;

-- The words to compare, without the definite article, so that رياض finds الرياضيات and either spelling finds the other.
create or replace function platform.search_words(t text) returns text
  language sql immutable parallel safe as $$
  select regexp_replace(' ' || platform.search_text(t), ' ال(?=[^ ])', ' ', 'g')
$$;

create or replace function platform.search_vector(t text) returns tsvector
  language sql immutable parallel safe as $$ select to_tsvector('simple', platform.search_words(t)) $$;

-- Every word typed must start a word of the text. Null (matches nothing) when nothing searchable was typed.
create or replace function platform.search_query(q text) returns tsquery
  language sql immutable parallel safe as $$
  select to_tsquery('simple', string_agg(quote_literal(w) || ':*', ' & '))
  from unnest(string_to_array(platform.search_words(q), ' ')) w where w <> ''
$$;

grant execute on function platform.search_text(text), platform.search_words(text), platform.search_vector(text), platform.search_query(text) to taallam_app;
