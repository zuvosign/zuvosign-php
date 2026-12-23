# Security

Please tell us about a security problem in this package or in the ZuvoSign API privately, by email to
hello@zuvosign.com, with "Security" in the subject. Do not open a public issue for it.

Tell us what you found, how to reproduce it, and which version you used. We answer within a few working days and tell
you when it is fixed. Please give us a fair time to fix it before you speak about it in public.

What this package does to keep your key safe:

- The key is sent only over https (plain http is allowed only for localhost, 127.0.0.1 and [::1]).
- The key is never part of `var_dump()`, `print_r()` or `var_export()` of the client, the client cannot be serialized,
  and the key is a sensitive parameter, so PHP 8.2 and newer leave it out of stack traces.
- The built-in HTTP client does not follow redirects, so the key never goes to another host.
- Webhook signatures are compared in constant time with `hash_equals()`, and old signatures are refused.
