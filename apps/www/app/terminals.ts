// Real answers of the packages. The PHP session leaves out the echo of the lines that
// only set something up. The Go and Rust ones leave out the imports, and their helpers
// are those of each repository's tests.
const go = `func TestAccess(t *testing.T) {
    ctx := newApp(t).Context()
    dana := &User{ID: 1}
    team := &Team{ID: 1}
    other := &Team{ID: 2}
    const ability = "repositories.write"

    scope := within(t, ctx, team)
    fmt.Println(allows(t, scope, dana, ability))

    place := pbac.In(team)
    member := must(pbac.FindOrCreateRoleIn(ctx, place, "member"))
    check(t, member.GivePermissionTo(ctx, ability))
    check(t, pbac.AssignRoleIn(ctx, place, dana, member))

    fmt.Println(allows(t, scope, dana, ability))
    otherScope := within(t, ctx, other)
    fmt.Println(allows(t, otherScope, dana, ability))
    fmt.Println(pbac.LastDecision(otherScope).Reason())
}
`;

const rust = `#[laravel::test(app = common::create)]
async fn access(app: Application) -> laravel::Result<()> {
    let (dana, ..) = fixtures().await?;
    let (_, other, team) = contexts().await?;
    let pbac = app.resolve::<Pbac>().await;
    let ability = "repositories.write";
    let write = || pbac.allows(&dana, ability, None);
    println!("{}", with_contexts([&team], write()).await?);

    let place = Place::of(&team);
    let member = Role::find_or_create("member", place.clone()).await?;
    member.give_permission_to(ability, None).await?;
    dana.assign_role(&member, place).await?;

    println!("{}", with_contexts([&team], write()).await?);
    println!("{}", with_contexts([&other], write()).await?);
    let inspect = pbac.inspect(&dana, ability, None);
    let decision = with_contexts([&other], inspect).await?;
    println!("{}", decision.expect("managed permission").reason());
    Ok(())
}
`;

const red = (text: string) => `\u001B[31m${text}\u001B[39m`;
const green = (text: string) => `\u001B[32m${text}\u001B[39m`;

export const terminals = [
  {
    label: 'PHP',
    title: 'Tinker',
    terminal: [
      { prompt: '>' },
      { command: 'use KirchDev\\Pbac\\Facades\\Pbac;' },
      { command: "$ability = 'repositories.write';" },
      { command: '$write = fn () => $dana->can($ability, $api);' },
      { command: '$check = fn () => Pbac::inContext($team, $write);' },
      { command: '$check()' },
      { output: '= \u001B[31mfalse\u001B[39m\n' },
      { command: "$roles = config('pbac.models.role');" },
      { command: "$member = $roles::findOrCreate('member', $team);" },
      { command: '$member->givePermissionTo($ability);' },
      { command: '$dana->assignRole($member, context: $team);' },
      { command: '$check()' },
      { output: '= \u001B[32mtrue\u001B[39m\n' },
      {
        command:
          "Pbac::policies()->save('freeze', 'all', permissions: [$ability], context: $team);"
      },
      { command: '$check()' },
      { output: '= \u001B[31mfalse\u001B[39m\n' },
      { command: 'Pbac::lastDecision()->trace()->formatted()' },
      {
        output:
          '= "policy_denied(id=1, name=freeze, context_type=team, context_id=1)"'
      }
    ]
  },
  {
    label: 'Go',
    title: 'access_test.go',
    terminal: [
      { command: 'cat access_test.go' },
      { output: go, delay: 1500 },
      { command: "go test -run 'TestAccess$' -v ." },
      {
        output: `=== RUN   TestAccess
${red('false')}
${green('true')}
${red('false')}
pbac.no_matching_role_permission
--- PASS: TestAccess (0.07s)
PASS`
      }
    ]
  },
  {
    label: 'Rust',
    title: 'tests/access.rs',
    terminal: [
      { command: 'cat tests/access.rs' },
      { output: rust, delay: 1500 },
      { command: 'cargo test --quiet --test access -- --nocapture' },
      {
        output: `running 1 test
${red('false')}
${green('true')}
${red('false')}
pbac.no_matching_role_permission
.
test result: ok. 1 passed; 0 failed; 0 ignored; 0 measured; 0 filtered out; finished in 0.09s`
      }
    ]
  }
];
