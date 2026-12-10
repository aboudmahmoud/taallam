-- Global search over people (M35). The expressions match SearchProvider in PeopleReading.kt.
drop index people.student_name_idx;
create index student_search_idx on people.student using gin
  (platform.search_vector(coalesce(full_name->>'ar', '') || ' ' || coalesce(full_name->>'en', '') || ' ' || student_code)) where deleted_at is null;
create index guardian_search_idx on people.guardian using gin
  (platform.search_vector(coalesce(full_name->>'ar', '') || ' ' || coalesce(full_name->>'en', ''))) where deleted_at is null;
