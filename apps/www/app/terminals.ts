// Real answers of the packages. The PHP session leaves out the echo of the lines that
// only set something up. The Go and Rust ones leave out the imports, and their helpers
// are those of each repository's tests.
const go = `func TestAccess(t *testing.T) {
    ctx := newApp(t, withOrganisations).Context()
    dana := &User{ID: 1}

    acme, globex := pbac.WithOrganisation(ctx, 1), pbac.WithOrganisation(ctx, 2)
    fmt.Println(pbac.Allows(acme, dana, "repositories.write"))

    member, _ := pbac.FindOrCreateOrganisationRole(ctx, 1, "member")
    member.GivePermissionTo(ctx, "repositories.write")
    pbac.AssignRole(ctx, dana, member)

    fmt.Println(pbac.Allows(acme, dana, "repositories.write"))
    fmt.Println(pbac.Allows(globex, dana, "repositories.write"))
    fmt.Println(pbac.LastDecision(globex).Reason())
}
`;

const rust = `#[laravel::test(app = common::with_organisations)]
async fn access(app: Application) -> laravel::Result<()> {
    let (dana, ..) = fixtures().await?;
    let pbac = app.resolve::<Pbac>().await;
    let write = || pbac.allows(&dana, "repositories.write", None);
    println!("{}", with_organisation(1, write()).await?);

    let member = Role::find_or_create("member", Some(1.into())).await?;
    member
        .give_permission_to("repositories.write", None)
        .await?;
    dana.assign_role(&member).await?;

    println!("{}", with_organisation(1, write()).await?);
    println!("{}", with_organisation(2, write()).await?);
    let decision = with_organisation(2, pbac.inspect(&dana, "repositories.write", None)).await?;
    println!("{}", decision.unwrap().reason());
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
      { command: 'use KirchDev\\Pbac\\{Facades\\Pbac, Models\\Role};' },
      {
        command:
          "$check = fn () => Pbac::inContext($team, fn () => $dana->can('repositories.write', $api));"
      },
      { command: '$check()' },
      { output: '= \u001B[31mfalse\u001B[39m\n' },
      {
        command:
          "Role::findOrCreate('member', $team)->givePermissionTo('repositories.write');"
      },
      { command: "$dana->assignRole('member', context: $team);" },
      { command: '$check()' },
      { output: '= \u001B[32mtrue\u001B[39m\n' },
      {
        command:
          "Pbac::policies()->save('freeze', appliesTo: 'all', permissions: ['repositories.write'], context: $team);"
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
${red('false')} <nil>
${green('true')} <nil>
${red('false')} <nil>
pbac.no_matching_role_permission
--- PASS: TestAccess (0.00s)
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
test result: ok. 1 passed; 0 failed; 0 ignored; 0 measured; 0 filtered out; finished in 0.03s`
      }
    ]
  }
];
